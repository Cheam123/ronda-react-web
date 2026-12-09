<?php

namespace App\Jobs;

use App\Models\Product;
use App\Models\ProductKnowledge;
use App\Services\Recommendation\Knowledge\SuggestionPreparation;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

/**
 * Writes a product's knowledge with Claude and embeds it, after admin saves
 * the product. Admin never waits for it. Never throws: a failure is logged,
 * the product keeps the knowledge it had, and `suggestions:prepare` retries.
 */
class PrepareProductKnowledge implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public $timeout = 120;

    public function __construct(public int $productId)
    {
        $this->afterCommit = true;
    }

    /**
     * Queues the job when the details Claude reads have changed (or the
     * product has no Claude-written knowledge yet): through the queue when
     * there is one (SQS on the server), otherwise right after the response.
     */
    public static function dispatchIfChanged(Product $product): void
    {
        $preparation = app(SuggestionPreparation::class);
        if (!$preparation->claudeReady() && !$preparation->embeddingsReady()) {
            return;
        }

        $row = ProductKnowledge::query()->where('product_id', $product->id)->first(['input_hash']);
        if ($row !== null && $row->input_hash === ProductKnowledge::inputHash($product)) {
            return;
        }

        if (config('queue.default') === 'sync') {
            static::dispatchAfterResponse($product->id);
        } else {
            static::dispatch($product->id);
        }
    }

    public function handle(SuggestionPreparation $preparation): void
    {
        try {
            $preparation->products([$this->productId]);
        } catch (\Throwable $e) {
            Log::warning('PrepareProductKnowledge failed', ['product_id' => $this->productId, 'error' => $e->getMessage()]);
        }
    }
}
