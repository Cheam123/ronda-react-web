<?php

namespace App\Jobs;

use App\Models\Leads;
use App\Services\Recommendation\Area\AreaScan;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

/**
 * Re-profiles an outlet's area after its location changes. It is
 * dispatched after the response, so saving an outlet doesn't wait for the
 * live place lookup. Never throws: this must not break saving an outlet.
 */
class ProfileOutletArea implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public $timeout = 60;

    public function __construct(public int $leadId)
    {
        $this->afterCommit = true;
    }

    /**
     * Profile the outlet soon: through the queue when there is one (SQS on
     * the server), otherwise right after the response so the rep isn't kept
     * waiting for the place lookup.
     */
    public static function dispatchSoon(int $leadId): void
    {
        if (config('queue.default') === 'sync') {
            static::dispatchAfterResponse($leadId);
        } else {
            static::dispatch($leadId);
        }
    }

    public function handle(AreaScan $scan): void
    {
        try {
            $lead = Leads::find($this->leadId);
            if ($lead === null) {
                return;
            }

            // A moved outlet needs fresh places, so the old counts are not reused.
            $scan->rescan($lead);
        } catch (\Throwable $e) {
            Log::warning('ProfileOutletArea failed', ['lead_id' => $this->leadId, 'error' => $e->getMessage()]);
        }
    }
}
