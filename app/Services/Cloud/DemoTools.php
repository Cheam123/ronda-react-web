<?php

namespace App\Services\Cloud;

use App\Jobs\DemoFailingJob;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * The System health page's demo tools: set off Ronda's alerts on purpose, so
 * the AWS monitoring can be shown working live (the viva) without SSH. Each
 * one is harmless and ends by itself:
 *
 *   - a test error line in the log (the error email and the LaravelErrors alarm);
 *   - a demo outage: /up answers "down" for a few minutes while the site keeps
 *     working (the ronda-uptime Lambda's "Ronda is down" and "back up" emails);
 *   - a job that fails on purpose (SQS, the worker's retries, Failed jobs).
 *
 * Off with CLOUDWATCH_DEMO_TOOLS=false.
 */
class DemoTools
{
    /** Until when /up answers "down" (a timestamp), while a demo outage runs. */
    public const OUTAGE_KEY = 'demo-tools:outage-until';

    public static function enabled(): bool
    {
        return (bool) config('cloudwatch.demo_tools', true);
    }

    /** Whether a demo outage is running now: /up then answers "down". */
    public static function outageActive(): bool
    {
        return self::enabled() && self::outageUntil() !== null;
    }

    public static function outageUntil(): ?CarbonImmutable
    {
        $until = Cache::get(self::OUTAGE_KEY);

        return is_int($until) && $until > time() ? CarbonImmutable::createFromTimestamp($until) : null;
    }

    public static function outageMinutes(): int
    {
        return max(1, (int) config('cloudwatch.demo_outage_minutes', 10));
    }

    /** Whether jobs go through a queue here; with sync they run inside the request. */
    public static function hasQueue(): bool
    {
        return config('queue.default') !== 'sync';
    }

    /** What the page needs to draw the panel. */
    public function state(): array
    {
        $until = self::outageUntil();

        return [
            'enabled'        => self::enabled(),
            'outage_minutes' => self::outageMinutes(),
            'outage_until'   => $until?->toIso8601String(),
            'outage_label'   => $until?->setTimezone(config('app.timezone'))->format('g:i A'),
            'queue'          => self::hasQueue(),
        ];
    }

    public function logError(User $user): void
    {
        Log::error('Viva demo error from the System health page', ['user_id' => $user->id]);
    }

    public function startOutage(User $user): CarbonImmutable
    {
        $until = CarbonImmutable::now()->addMinutes(self::outageMinutes());
        Cache::put(self::OUTAGE_KEY, $until->getTimestamp(), $until);
        Log::info('Demo outage started from the System health page', ['user_id' => $user->id, 'until' => $until->toIso8601String()]);

        return $until;
    }

    public function endOutage(User $user): void
    {
        Cache::forget(self::OUTAGE_KEY);
        Log::info('Demo outage ended from the System health page', ['user_id' => $user->id]);
    }

    public function queueFailingJob(): void
    {
        DemoFailingJob::dispatch();
    }
}
