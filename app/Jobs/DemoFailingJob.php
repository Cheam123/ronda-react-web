<?php

namespace App\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use RuntimeException;

/**
 * A job that always fails, queued from the System health page's demo tools
 * (App\Services\Cloud\DemoTools). It shows the background-job path working:
 * through SQS to the worker, three tries a few seconds apart, then a row
 * under Failed jobs. It touches nothing.
 */
class DemoFailingJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public $tries = 3;

    public $timeout = 30;

    /** Seconds before the second and third tries. */
    public function backoff(): array
    {
        return [5, 10];
    }

    public function handle(): void
    {
        throw new RuntimeException('Viva demo: this job fails on purpose, to show the retries and the failed jobs list.');
    }
}
