<?php

namespace App\Console\Commands;

use App\Support\Thumbnails;
use Aws\Exception\AwsException;
use Aws\Lambda\LambdaClient;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;

/**
 * Thumbnails for photos uploaded before the ronda-thumbnails Lambda existed.
 *
 * Lists the photos under the upload folders on the s3 disk that have no
 * thumbs/ copy, and invokes the Lambda for each with the same S3 event it gets
 * on an upload. The invokes are asynchronous (InvocationType Event): this
 * returns at once and the thumbnails appear over the next minute. Running it
 * again finds only what is still missing, so it is safe to repeat.
 *
 * On the server it uses the EC2 instance role, which needs
 * lambda:InvokeFunction on the function and s3:ListBucket on the bucket
 * (aws/lambda/thumbnails/README.md has the policy).
 */
class ThumbsBackfill extends Command
{
    protected $signature = 'thumbs:backfill
                            {--dry-run : List the photos that have no thumbnail, without invoking the Lambda}
                            {--limit= : Invoke for at most this many photos}';

    protected $description = 'Ask the ronda-thumbnails Lambda for thumbnails of photos that have none.';

    public function handle(): int
    {
        $bucket   = (string) config('filesystems.disks.s3.bucket');
        $function = (string) config('filesystems.disks.s3.thumbnails_function');
        $dryRun   = (bool) $this->option('dry-run');
        $limit    = $this->option('limit') !== null ? max(0, (int) $this->option('limit')) : null;

        if ($bucket === '') {
            $this->error('AWS_BUCKET is not set, so there is no bucket to look in.');

            return self::FAILURE;
        }

        $missing = $this->photosWithoutThumbnails();

        if ($missing === []) {
            $this->info('Every photo already has a thumbnail.');

            return self::SUCCESS;
        }

        $this->line(sprintf('%d photo(s) have no thumbnail.', count($missing)));

        if ($dryRun) {
            foreach ($missing as $key) {
                $this->line("  {$key}");
            }
            $this->comment('Dry run: nothing was invoked.');

            return self::SUCCESS;
        }

        $todo   = $limit !== null ? array_slice($missing, 0, $limit) : $missing;
        $lambda = $this->lambda();
        $asked  = 0;

        foreach ($todo as $key) {
            try {
                $lambda->invoke([
                    'FunctionName'   => $function,
                    'InvocationType' => 'Event',
                    'Payload'        => json_encode($this->s3Event($bucket, $key), JSON_UNESCAPED_SLASHES),
                ]);
                $asked++;
            } catch (AwsException $e) {
                // A missing permission or a wrong function name fails every
                // call alike, so stop at the first instead of repeating it.
                $this->error("Could not invoke {$function} for {$key}: " . ($e->getAwsErrorMessage() ?: $e->getMessage()));
                $this->line("Asked for {$asked} before stopping.");

                return self::FAILURE;
            }
        }

        $this->info("Asked {$function} for {$asked} thumbnail(s). They appear under thumbs/ within a minute.");
        if ($asked < count($missing)) {
            $this->line(sprintf('%d more are left: run this again.', count($missing) - $asked));
        }
        $this->line('Run with --dry-run afterwards to check; any failures are in the function\'s CloudWatch logs.');

        return self::SUCCESS;
    }

    /**
     * Photo keys under the upload folders with no thumbs/ copy, in key order.
     *
     * @return array<int, string>
     */
    private function photosWithoutThumbnails(): array
    {
        $disk   = Storage::disk('s3');
        $thumbs = array_flip($disk->allFiles(rtrim(Thumbnails::PREFIX, '/')));

        $missing = [];
        foreach (Thumbnails::uploadPrefixes() as $prefix) {
            foreach ($disk->allFiles(rtrim($prefix, '/')) as $key) {
                if (Thumbnails::isThumbnailed($key) && !isset($thumbs[Thumbnails::key($key)])) {
                    $missing[] = $key;
                }
            }
        }

        sort($missing);

        return $missing;
    }

    /**
     * The event S3 sends on an upload, for one object. S3 URL-encodes the key
     * (a space as "+"), and the Lambda decodes it the same way.
     */
    private function s3Event(string $bucket, string $key): array
    {
        return [
            'Records' => [[
                'eventVersion' => '2.1',
                'eventSource'  => 'aws:s3',
                'awsRegion'    => $this->region(),
                'eventName'    => 'ObjectCreated:Put',
                'eventTime'    => now()->toIso8601ZuluString(),
                's3'           => [
                    's3SchemaVersion' => '1.0',
                    'bucket'          => ['name' => $bucket, 'arn' => "arn:aws:s3:::{$bucket}"],
                    'object'          => ['key' => str_replace('%2F', '/', urlencode($key))],
                ],
            ]],
        ];
    }

    /**
     * The Lambda client. With no AWS keys in .env (the server) the SDK uses
     * the EC2 instance role. Resolved through the container so tests can
     * swap in a fake.
     */
    private function lambda(): LambdaClient
    {
        $args = ['region' => $this->region(), 'version' => 'latest'];

        $key    = config('filesystems.disks.s3.key');
        $secret = config('filesystems.disks.s3.secret');
        if ($key && $secret) {
            $args['credentials'] = ['key' => $key, 'secret' => $secret];
        }

        return $this->laravel->make(LambdaClient::class, ['args' => $args]);
    }

    private function region(): string
    {
        return (string) (config('filesystems.disks.s3.region') ?: 'ap-southeast-2');
    }
}
