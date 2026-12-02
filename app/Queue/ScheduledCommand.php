<?php

namespace App\Queue;

use Illuminate\Contracts\Queue\Job;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Log;

/**
 * A timed command started by Amazon EventBridge Scheduler (SCHEDULE_SOURCE=eventbridge).
 *
 * Each schedule sends a message to the SQS queue shaped like a Laravel job,
 * so the ordinary queue worker picks it up and calls fire():
 *
 *   {"job":"App\\Queue\\ScheduledCommand@fire","data":{"command":"digest:daily"},
 *    "uuid":"<aws.scheduler.execution-id>","displayName":"digest:daily","maxTries":1,"timeout":600}
 *
 * Only the commands listed here can run this way, whatever a message asks for.
 */
class ScheduledCommand
{
    /** The schedule's name in EventBridge => [command, EventBridge cron expression]. Times are in the app's timezone. */
    public const SCHEDULES = [
        'ronda-zip-clear'                 => ['zip:clear', 'cron(30 1 * * ? *)'],
        'ronda-form-clear-orphan-uploads' => ['form:clear-orphan-uploads', 'cron(45 1 * * ? *)'],
        'ronda-task-reset-submit-count'   => ['task:reset-submit-count', 'cron(15 2 * * ? *)'],
        'ronda-digest-daily'              => ['digest:daily', 'cron(0 7 * * ? *)'],
        'ronda-tasks-check-risk'          => ['tasks:check-risk', 'cron(0 * * * ? *)'],
        // Only when the monthly area refresh is on (AREA_LIVE_MONTHLY_REFRESH): every lookup is paid for.
        'ronda-area-profile-monthly'      => ['area:profile --live --stale=30', 'cron(0 3 1 * ? *)'],
    ];

    /** Seconds a scheduled command may run before the worker stops it. */
    public const TIMEOUT = 600;

    /** @return string[] the commands a schedule may run */
    public static function commands(): array
    {
        return array_column(self::SCHEDULES, 0);
    }

    /** The message a schedule sends for one command, as EventBridge's target input. */
    public static function message(string $command): string
    {
        return json_encode([
            'job'         => self::class . '@fire',
            'data'        => ['command' => $command],
            'uuid'        => '<aws.scheduler.execution-id>',
            'displayName' => $command,
            'maxTries'    => 1,
            'timeout'     => self::TIMEOUT,
        ], JSON_UNESCAPED_SLASHES);
    }

    /** Called by the queue worker for a schedule's message. */
    public function fire(Job $job, array $data): void
    {
        $command = trim((string) ($data['command'] ?? ''));

        if (!in_array($command, self::commands(), true)) {
            Log::warning('Scheduled command refused: not on the list', ['command' => $command]);
            $job->delete();

            return;
        }

        $started = microtime(true);
        $exit    = Artisan::call($command);

        Log::info('Scheduled command ran', [
            'command' => $command,
            'exit'    => $exit,
            'seconds' => round(microtime(true) - $started, 1),
        ]);

        $job->delete();
    }

    /** The worker calls this when the command threw; the error line feeds the Laravel errors alarm. */
    public function failed(array $data, \Throwable $e): void
    {
        Log::error('Scheduled command failed', ['command' => $data['command'] ?? null, 'error' => $e->getMessage()]);
    }
}
