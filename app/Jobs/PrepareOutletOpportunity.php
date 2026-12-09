<?php

namespace App\Jobs;

use App\Models\Leads;
use App\Models\OutletOpportunity;
use App\Services\Recommendation\Knowledge\SuggestionPreparation;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

/**
 * Writes an outlet's opportunity profile with Claude and embeds its lines,
 * after its type, main customers, goals, halal or area change. Never on a
 * page view or an order. Never throws: this must not break saving an outlet.
 */
class PrepareOutletOpportunity implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public $timeout = 120;

    public function __construct(public int $leadId)
    {
        $this->afterCommit = true;
    }

    /** Queues the job when what Claude reads about the outlet has changed, as PrepareProductKnowledge does. */
    public static function dispatchIfChanged(Leads $lead): void
    {
        $preparation = app(SuggestionPreparation::class);
        if (!$preparation->claudeReady() && !$preparation->embeddingsReady()) {
            return;
        }

        $row = OutletOpportunity::query()->where('lead_id', $lead->id)->first(['input_hash']);
        if ($row !== null && $row->input_hash === OutletOpportunity::inputHash($lead)) {
            return;
        }

        if (config('queue.default') === 'sync') {
            static::dispatchAfterResponse($lead->id);
        } else {
            static::dispatch($lead->id);
        }
    }

    public function handle(SuggestionPreparation $preparation): void
    {
        try {
            $preparation->outlets([$this->leadId]);
        } catch (\Throwable $e) {
            Log::warning('PrepareOutletOpportunity failed', ['lead_id' => $this->leadId, 'error' => $e->getMessage()]);
        }
    }
}
