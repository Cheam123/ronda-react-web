<?php

namespace App\Services\Recommendation;

use App\Models\Leads;
use App\Models\Order;
use App\Models\OrderLine;
use App\Models\OutletOpportunity;
use App\Models\Product;
use App\Models\ProductKnowledge;
use App\Models\ProductSuggestion;
use App\Models\RecommendationFeedback;
use App\Models\SuggestionVersion;
use App\Models\User;
use App\Services\Recommendation\Knowledge\Embedder;
use App\Support\OutletLists;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Product suggestions for an outlet, from the database: gathers what is known
 * about the outlet (its type, main customers, halal, area, orders and
 * opportunity profile) and the catalogue (each product's knowledge), asks
 * ProductFit to rank the products, saves the ones shown to a rep, and records
 * the rep's answers.
 *
 * Nothing here calls Claude or the embedding model: the knowledge, the
 * opportunity profile and their vectors were prepared in the background
 * (SuggestionPreparation). The suggestions are worked out fresh every time,
 * so an edit to the outlet, a purchase or an answer changes them straight
 * away.
 */
final class ProductSuggestions
{
    private ?array $productFacts = null;

    public function __construct(private Embedder $embedder)
    {
    }

    /**
     * The outlet's suggestions for its page, the app or Ask Ronda.
     *
     * With $record, the first `limit` are saved as shown (ProductSuggestion),
     * with the rep who saw them, so their answers and later orders can be
     * traced back to exactly what they saw.
     */
    public function forLead(Leads $lead, bool $record = false): array
    {
        $version = SuggestionVersion::current();
        $inputs  = $this->inputs($lead);
        $ranked  = $this->rank($inputs, $version);
        $limit   = max(1, (int) $version->setting('limit'));
        $ids     = $record ? $this->record($lead, array_slice($ranked, 0, $limit), $inputs, $version, request()?->user()?->id) : [];
        $answers = RecommendationFeedback::answersFor($lead);

        $present = fn (array $item) => $item + [
            'suggestion_id' => $ids[$item['product_id']] ?? null,
            'level_label'   => $item['level'] === 'strong' ? 'Strong fit' : 'Possible fit',
            'answer'        => $answers['product_feedback'][$item['product_id']] ?? null,
            'reason'        => $answers['product_reasons'][$item['product_id']] ?? null,
            'note'          => $answers['product_notes'][$item['product_id']] ?? null,
        ];

        return [
            'suggestions' => array_map($present, array_slice($ranked, 0, $limit)),
            'more'        => array_map($present, array_slice($ranked, $limit)),
            'version'     => $version->number(),
            'opportunity' => $inputs['profile']?->present(),
            'based_on'    => $this->basedOn($inputs),
            'missing'     => $this->missing($lead, $inputs),
            'answers'     => $answers,
            'statuses'    => RecommendationFeedback::STATUSES,
            'reasons'     => RecommendationFeedback::REASONS,
        ];
    }

    /**
     * Everything the rules need to know about one outlet.
     *
     * @return array{outlet: array, hidden: int[], bought: int[], area_source: ?string, profile: ?OutletOpportunity}
     */
    public function inputs(Leads $lead): array
    {
        $settings = (array) config('ife.recommendation.products', []);
        $profile  = OutletOpportunity::query()->where('lead_id', $lead->id)->first();

        $outlet = [
            'type'        => $lead->business_category !== null ? (int) $lead->business_category : null,
            // Who it serves, in the rep's words. What is around it is the area part, on its own.
            'customers'   => array_values($lead->main_customers ?? []),
            'goals'       => array_values($lead->improvement_goals ?? []),
            'area'        => $lead->areaForRanking(),
            'halal_only'  => (bool) $lead->is_halal,
            'opportunity' => $profile?->vectors($this->embedder->model()) ?? [],
        ];

        $since  = Carbon::now()->subDays((int) ($settings['hide_days'] ?? 90));
        $hidden = [];
        foreach (RecommendationFeedback::latestProductsByLead([$lead->id])[$lead->id] ?? [] as $productId => $row) {
            if (in_array($row->status, RecommendationFeedback::HIDES, true) && $row->created_at->gte($since)) {
                $hidden[] = (int) $productId;
            }
        }

        return [
            'outlet'      => $outlet,
            'hidden'      => $hidden,
            'bought'      => $this->boughtBy([$lead->id], (int) ($settings['bought_days'] ?? 180))[$lead->id] ?? [],
            'area_source' => $lead->area_source,
            'profile'     => $profile,
        ];
    }

    /** Ranks every product for one outlet's inputs (see inputs()). */
    public function rank(array $inputs, ?SuggestionVersion $version = null, array $overrides = []): array
    {
        return $this->fit($version, $overrides)->rank(
            $inputs['outlet'],
            $this->productFacts(),
            $inputs['hidden'],
            $inputs['bought'],
        );
    }

    /** The rules with a version's settings; $overrides replaces any of them (a check tries other weights). */
    public function fit(?SuggestionVersion $version = null, array $overrides = []): ProductFit
    {
        $version ??= SuggestionVersion::current();

        return new ProductFit(
            $overrides + [
                'weights'      => (array) $version->setting('weights'),
                'min_score'    => (float) $version->setting('min_score'),
                'strong_score' => (float) config('ife.recommendation.products.strong_score', 0.8),
                'min_coverage' => (float) $version->setting('min_coverage'),
                'match_reason' => (float) config('ife.recommendation.products.match_reason', 0.75),
            ],
            [
                'types'  => \App\Helpers\Helper::getBusinessCategoryListing(),
                'groups' => OutletLists::customerGroups(),
            ],
        );
    }

    /**
     * Products each outlet ordered on confirmed orders within $days.
     *
     * @param int[] $leadIds
     * @return array<int, int[]> lead id => product ids
     */
    public function boughtBy(array $leadIds, int $days, ?Carbon $until = null): array
    {
        $until ??= Carbon::now();

        return OrderLine::query()
            ->join('orders', 'orders.id', '=', 'order_lines.order_id')
            ->whereIn('orders.lead_id', $leadIds)
            ->where('orders.status', Order::STATUS_CONFIRMED)
            ->whereNull('orders.deleted_at')
            ->where('orders.order_date', '>=', $until->copy()->subDays($days)->toDateString())
            ->where('orders.order_date', '<=', $until->toDateString())
            ->distinct()
            ->get(['orders.lead_id', 'order_lines.product_id'])
            ->groupBy('lead_id')
            ->map(fn ($rows) => $rows->pluck('product_id')->map(fn ($id) => (int) $id)->values()->all())
            ->all();
    }

    /**
     * Every product that has knowledge, as the rules read it, loaded once.
     * A product without knowledge yet (just added, Claude still writing)
     * isn't here, so it isn't suggested.
     */
    public function productFacts(): array
    {
        if ($this->productFacts !== null) {
            return $this->productFacts;
        }

        $products  = Product::query()->orderBy('name')->get()->keyBy('id');
        $knowledge = ProductKnowledge::query()->whereIn('product_id', $products->keys())->get()->keyBy('product_id');
        $model     = $this->embedder->model();

        $facts = [];
        foreach ($products as $product) {
            $row = $knowledge->get($product->id);
            if ($row === null) {
                continue;
            }
            $known   = ProductKnowledge::normalise($row->knowledge);
            $facts[] = [
                'id'              => $product->id,
                'name'            => $product->name,
                'category'        => $product->category,
                'description'     => $product->description,
                'unit'            => $product->unit,
                'unit_price'      => (float) $product->unit_price,
                'is_halal'        => $product->is_halal,
                'is_active'       => (bool) $product->is_active,
                'drinks'          => $known['drinks'],
                'other_uses'      => $known['other_uses'],
                'outlet_types'    => $known['outlet_types'],
                'customer_groups' => $known['customer_groups'],
                'vector'          => $row->embedding_model === $model && is_array($row->embedding) ? array_map('floatval', $row->embedding) : null,
                'source'          => $row->source,
            ];
        }

        return $this->productFacts = $facts;
    }

    /**
     * Saves what was shown. The same product with the same fit under the same
     * version only moves last_shown_at; anything else is a new row, so a
     * record always says what the rep actually saw.
     *
     * @return array<int, int> product id => suggestion id
     */
    public function record(Leads $lead, array $shown, array $inputs, SuggestionVersion $version, ?int $userId = null): array
    {
        if ($shown === []) {
            return [];
        }

        $now    = Carbon::now();
        $latest = ProductSuggestion::query()
            ->where('lead_id', $lead->id)
            ->whereIn('product_id', array_column($shown, 'product_id'))
            ->orderBy('id')
            ->get()
            ->keyBy('product_id');

        $ids = [];
        DB::transaction(function () use ($lead, $shown, $inputs, $version, $now, $latest, $userId, &$ids) {
            foreach (array_values($shown) as $index => $item) {
                $last = $latest->get($item['product_id']);
                if ($last !== null && $last->suggestion_version_id === $version->id && abs($last->score - $item['score']) < 0.0005) {
                    $last->forceFill(['last_shown_at' => $now])->saveQuietly();
                    $ids[$item['product_id']] = $last->id;
                    continue;
                }

                $ids[$item['product_id']] = ProductSuggestion::create([
                    'lead_id'               => $lead->id,
                    'product_id'            => $item['product_id'],
                    'user_id'               => $userId,
                    'suggestion_version_id' => $version->id,
                    'score'                 => $item['score'],
                    'rank'                  => min(255, $index + 1),
                    'parts'                 => $item['parts'],
                    'reasons'               => $item['reasons'],
                    'inputs'                => $this->inputsSnapshot($inputs, $item['product_id']),
                    'first_shown_at'        => $now,
                    'last_shown_at'         => $now,
                ])->id;
            }
        });

        return $ids;
    }

    /**
     * Saves a rep's answer about a product at an outlet, tied to the newest
     * suggestion of it there. A product answered from "Show more" is saved as
     * shown first, so every answer has the suggestion it was about.
     *
     * @param array{product_id: int, status: string, reason?: ?string, note?: ?string} $data validated input
     */
    public function answer(Leads $lead, User $user, array $data): RecommendationFeedback
    {
        $productId  = (int) $data['product_id'];
        $suggestion = ProductSuggestion::query()->where('lead_id', $lead->id)->where('product_id', $productId)->latest('id')->first();

        if ($suggestion === null && $data['status'] !== 'cleared') {
            $version = SuggestionVersion::current();
            $inputs  = $this->inputs($lead);
            $ranked  = $this->rank($inputs, $version);
            $index   = array_search($productId, array_column($ranked, 'product_id'), true);
            if ($index !== false) {
                $ids        = $this->record($lead, [$ranked[$index]], $inputs, $version, $user->id);
                $suggestion = ProductSuggestion::find($ids[$productId] ?? 0);
                $suggestion?->forceFill(['rank' => min(255, $index + 1)])->saveQuietly();
            }
        }

        $note = trim((string) ($data['note'] ?? ''));

        return RecommendationFeedback::create([
            'lead_id'               => $lead->id,
            'product_id'            => $productId,
            'product_suggestion_id' => $suggestion?->id,
            'user_id'               => $user->id,
            'status'                => $data['status'],
            'reason'                => $data['status'] === 'not_interested' ? ($data['reason'] ?? null) : null,
            'note'                  => $data['status'] === 'cleared' || $note === '' ? null : mb_substr($note, 0, 500),
        ]);
    }

    /** What a suggestion was based on, kept with it. */
    private function inputsSnapshot(array $inputs, int $productId): array
    {
        $outlet  = $inputs['outlet'];
        $product = collect($this->productFacts())->firstWhere('id', $productId);

        return [
            'type'             => $outlet['type'],
            'customers'        => $outlet['customers'],
            'goals'            => $outlet['goals'],
            'halal_only'       => $outlet['halal_only'],
            'area_source'      => $inputs['area_source'],
            'area_types'       => array_keys($outlet['area']['shares'] ?? []),
            'bought'           => count($inputs['bought']),
            'knowledge_source' => $product['source'] ?? null,
            'profile_written'  => optional($inputs['profile']?->generated_at)->toIso8601String(),
            'matched'          => $outlet['opportunity'] !== [] && ($product['vector'] ?? null) !== null,
        ];
    }

    /** @return string[] "their outlet type", "their main customers"… */
    private function basedOn(array $inputs): array
    {
        $outlet = $inputs['outlet'];

        return array_keys(array_filter([
            "Claude's reading of the outlet" => $outlet['opportunity'] !== [],
            'their outlet type'              => $outlet['type'] !== null,
            'their main customers'           => $outlet['customers'] !== [],
            'the places around them'         => ($outlet['area']['shares'] ?? []) !== [],
            'what they already order'        => $inputs['bought'] !== [],
        ]));
    }

    /** @return string[] what would make the suggestions closer, most useful first */
    private function missing(Leads $lead, array $inputs): array
    {
        $outlet = $inputs['outlet'];

        return array_values(array_filter([
            $outlet['type'] !== null ? null : 'Choose the outlet type.',
            $outlet['customers'] !== [] ? null : 'Add their main customers.',
            $lead->latitude !== null && $lead->longitude !== null ? null : 'Put the outlet on the map to see who is around it.',
        ]));
    }
}
