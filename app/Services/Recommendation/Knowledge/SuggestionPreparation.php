<?php

namespace App\Services\Recommendation\Knowledge;

use App\Models\Leads;
use App\Models\OutletOpportunity;
use App\Models\Product;
use App\Models\ProductKnowledge;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;

/**
 * Gets products and outlets ready for product suggestions, in the
 * background: Claude writes what changed (a product's knowledge, an outlet's
 * opportunity profile), then the embedding model turns the texts into
 * vectors. Anything unchanged is left alone, so running it again costs
 * nothing. The jobs and `php artisan suggestions:prepare` both use it.
 *
 * Without Claude, products keep their starting knowledge and outlets get no
 * profile; without embeddings, nothing gets vectors. Suggestions then rank
 * on the parts that are known.
 */
class SuggestionPreparation
{
    /** Claude calls made and tokens used since this object was made, for the command's summary. */
    public array $usage = ['calls' => 0, 'input_tokens' => 0, 'output_tokens' => 0];

    public function __construct(
        private ProductKnowledgeWriter $products,
        private OutletOpportunityWriter $outlets,
        private Embedder $embedder,
    ) {
    }

    public function claudeReady(): bool
    {
        return $this->products->isConfigured();
    }

    public function embeddingsReady(): bool
    {
        return $this->embedder->isConfigured();
    }

    /**
     * Writes out-of-date knowledge with Claude (all of it with $fresh) and
     * embeds every product text that has no vector from the model in use.
     *
     * @param int[]|null $ids null for every product in the catalogue
     * @return array{written: int, embedded: int, failed: array<int, string>}
     */
    public function products(?array $ids = null, bool $fresh = false): array
    {
        $result   = ['written' => 0, 'embedded' => 0, 'failed' => []];
        $products = Product::query()->when($ids !== null, fn ($query) => $query->whereKey($ids))->orderBy('id')->get();
        $rows     = ProductKnowledge::query()->whereIn('product_id', $products->pluck('id'))->get()->keyBy('product_id');

        foreach ($products as $product) {
            $row  = $rows->get($product->id);
            $hash = ProductKnowledge::inputHash($product);
            if (!$this->products->isConfigured() || (!$fresh && $row !== null && $row->input_hash === $hash)) {
                continue;
            }

            try {
                $answer = $this->products->write($product);
                $this->count($answer);
                $row = ProductKnowledge::updateOrCreate(['product_id' => $product->id], [
                    'source'       => ProductKnowledge::SOURCE_CLAUDE,
                    'input_hash'   => $hash,
                    'model'        => $answer['model'],
                    'knowledge'    => $answer['knowledge'],
                    'generated_at' => Carbon::now(),
                    'error'        => null,
                ]);
                $rows->put($product->id, $row);
                $result['written']++;
            } catch (\Throwable $e) {
                $result['failed'][$product->id] = $e->getMessage();
                $row?->forceFill(['error' => mb_substr($e->getMessage(), 0, 500)])->save();
                Log::warning('Product knowledge not written', ['product_id' => $product->id, 'error' => $e->getMessage()]);
            }
        }

        // The texts the embedding model reads, kept in step with the knowledge.
        $pending = [];
        foreach ($products as $product) {
            $row = $rows->get($product->id);
            if ($row === null) {
                continue;
            }
            $text = ProductKnowledge::passage($product, $row->knowledge ?? []);
            if ($row->text !== $text) {
                $row->forceFill(['text' => $text, 'embedding' => null, 'embedding_model' => null])->save();
            }
            if ($row->embedding === null || $row->embedding_model !== $this->embedder->model()) {
                $pending[$product->id] = ['type' => 'passage', 'text' => $text];
            }
        }

        if ($pending !== [] && $this->embedder->isConfigured()) {
            try {
                foreach ($this->embedder->embed($pending) as $productId => $vector) {
                    $rows->get($productId)->forceFill(['embedding' => $vector, 'embedding_model' => $this->embedder->model()])->save();
                    $result['embedded']++;
                }
            } catch (\Throwable $e) {
                Log::warning('Product knowledge not embedded', ['error' => $e->getMessage()]);
                foreach (array_keys($pending) as $productId) {
                    $result['failed'][$productId] ??= $e->getMessage();
                }
            }
        }

        return $result;
    }

    /**
     * Writes out-of-date opportunity profiles with Claude (all with $fresh)
     * and embeds the lines of every profile without vectors from the model
     * in use.
     *
     * @param int[]|null $ids null for every outlet
     * @return array{written: int, embedded: int, failed: array<int, string>}
     */
    public function outlets(?array $ids = null, bool $fresh = false): array
    {
        $result = ['written' => 0, 'embedded' => 0, 'failed' => []];
        $leads  = Leads::query()->when($ids !== null, fn ($query) => $query->whereKey($ids))->orderBy('id')->get();
        $rows   = OutletOpportunity::query()->whereIn('lead_id', $leads->pluck('id'))->get()->keyBy('lead_id');

        foreach ($leads as $lead) {
            $row  = $rows->get($lead->id);
            $hash = OutletOpportunity::inputHash($lead);
            if (!$this->outlets->isConfigured() || (!$fresh && $row !== null && $row->input_hash === $hash)) {
                continue;
            }

            try {
                $answer = $this->outlets->write($lead);
                $this->count($answer);
                $row = OutletOpportunity::updateOrCreate(['lead_id' => $lead->id], [
                    'input_hash'      => $hash,
                    'model'           => $answer['model'],
                    'profile'         => $answer['profile'],
                    'embeddings'      => null,
                    'embedding_model' => null,
                    'generated_at'    => Carbon::now(),
                    'error'           => null,
                ]);
                $rows->put($lead->id, $row);
                $result['written']++;
            } catch (\Throwable $e) {
                $result['failed'][$lead->id] = $e->getMessage();
                $row?->forceFill(['error' => mb_substr($e->getMessage(), 0, 500)])->save();
                Log::warning('Outlet opportunity profile not written', ['lead_id' => $lead->id, 'error' => $e->getMessage()]);
            }
        }

        // Every line of every profile still without vectors, in one run of the model.
        $pending = [];
        foreach ($rows as $leadId => $row) {
            if ($row->lines() !== [] && ($row->embeddings === null || $row->embedding_model !== $this->embedder->model())) {
                foreach ($row->lines() as $index => $line) {
                    $pending["{$leadId}:{$index}"] = ['type' => 'query', 'text' => $line];
                }
            }
        }

        if ($pending !== [] && $this->embedder->isConfigured()) {
            try {
                $vectors = [];
                foreach ($this->embedder->embed($pending) as $key => $vector) {
                    [$leadId, $index]           = explode(':', (string) $key);
                    $vectors[(int) $leadId][(int) $index] = $vector;
                }
                foreach ($vectors as $leadId => $lines) {
                    ksort($lines);
                    $rows->get($leadId)->forceFill(['embeddings' => array_values($lines), 'embedding_model' => $this->embedder->model()])->save();
                    $result['embedded']++;
                }
            } catch (\Throwable $e) {
                Log::warning('Outlet opportunity lines not embedded', ['error' => $e->getMessage()]);
                foreach (array_keys($pending) as $key) {
                    $result['failed'][(int) explode(':', (string) $key)[0]] ??= $e->getMessage();
                }
            }
        }

        return $result;
    }

    private function count(array $answer): void
    {
        $this->usage['calls']++;
        $this->usage['input_tokens']  += (int) ($answer['input_tokens'] ?? 0);
        $this->usage['output_tokens'] += (int) ($answer['output_tokens'] ?? 0);
    }
}
