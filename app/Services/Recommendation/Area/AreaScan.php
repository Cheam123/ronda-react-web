<?php

namespace App\Services\Recommendation\Area;

use App\Jobs\PrepareOutletOpportunity;
use App\Models\Leads;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Looks up what is around an outlet's pin again and saves it: after the
 * outlet is added or moved (ProfileOutletArea), and when someone presses
 * "Scan surroundings" on the web outlet page or the phone's outlet details.
 * Nothing runs it on a timer, since every live lookup is paid for.
 */
final class AreaScan
{
    /** One requested scan per outlet in this many seconds. */
    public const COOLDOWN = 300;

    public function __construct(private AreaProfiler $profiler)
    {
    }

    /** Whether "Scan surroundings" can run for this outlet: a live lookup to ask, and a pin to ask about. */
    public static function flags(Leads $lead): array
    {
        return [
            'available' => AmazonPlaceLookup::live(),
            'located'   => $lead->latitude !== null && $lead->longitude !== null,
        ];
    }

    /**
     * Fresh places for the outlet's location, saved on the outlet.
     *
     * @return array{area_types: ?array, nearby_counts: ?array, area_source: string, area_details: ?array}
     */
    public function rescan(Leads $lead): array
    {
        // Old counts are left out on purpose, so the places are fetched again.
        $profile = $this->profiler->profile([
            'latitude'  => $lead->latitude,
            'longitude' => $lead->longitude,
        ]);

        Leads::withoutTimestamps(fn () => Leads::whereKey($lead->id)->update(Leads::areaColumns($profile)));

        return $profile;
    }

    /**
     * A scan someone asked for, with the rules both apps share: only with
     * Amazon Location set up, only for an outlet with a pin, and at most
     * once per outlet in COOLDOWN seconds.
     *
     * @return array{ok: bool, status: int, message: string, area?: ?array}
     */
    public function requested(Leads $lead, int $userId): array
    {
        if (!AmazonPlaceLookup::live()) {
            return ['ok' => false, 'status' => 400, 'message' => "Amazon Location isn't set up here, so there's nothing new to look up."];
        }

        if ($lead->latitude === null || $lead->longitude === null) {
            return ['ok' => false, 'status' => 400, 'message' => 'This outlet has no location yet. Stamp or pick its location first, then scan.'];
        }

        // Taken before the lookup, so a double tap can't pay twice.
        $key = 'area-scan:' . $lead->id;
        if (RateLimiter::tooManyAttempts($key, 1)) {
            $minutes = (int) ceil(RateLimiter::availableIn($key) / 60);

            return [
                'ok'      => false,
                'status'  => 429,
                'message' => 'This outlet was scanned a few minutes ago. You can scan it again in ' . $minutes . ' ' . ($minutes === 1 ? 'minute' : 'minutes') . '.',
            ];
        }
        RateLimiter::hit($key, self::COOLDOWN);

        $profile = $this->rescan($lead);
        PrepareOutletOpportunity::dispatchIfChanged($lead->fresh());

        Log::info('Area scanned', ['lead_id' => $lead->id, 'user_id' => $userId, 'source' => $profile['area_source']]);

        if ($profile['area_source'] !== 'amazon') {
            // Amazon didn't answer and the seeded list stood in: let them try again soon.
            RateLimiter::clear($key);
            $message = "Amazon Location couldn't be reached, so the seeded list was used. Try again in a little while.";
        } else {
            $found   = array_sum($profile['nearby_counts'] ?? []);
            $message = $found === 1 ? 'Scanned. 1 place found nearby.' : "Scanned. {$found} places found nearby.";
        }

        return ['ok' => true, 'status' => 200, 'message' => $message, 'area' => $lead->fresh()->areaProfile()];
    }
}
