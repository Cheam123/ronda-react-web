<?php

namespace App\Services\Cloud;

use Aws\CloudWatch\CloudWatchClient;
use Aws\Exception\AwsException;
use Aws\Exception\CredentialsException;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use GuzzleHttp\Promise\Utils;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * What the admin System health page shows: Ronda's CloudWatch alarms, a few
 * metrics over the last three hours, the failed-jobs count and the newest
 * errors in the server's own log files.
 *
 * CloudWatch is read with DescribeAlarms and GetMetricStatistics only (both
 * inside the free API allowance; GetMetricData is paid) through the default
 * credential chain, which is the ronda-server instance role on EC2. One
 * reading is cached for config('cloudwatch.cache_seconds'). When CloudWatch is
 * switched off or anything about it fails, the reading says "not connected"
 * and still carries the failed jobs and log errors, which come from Ronda
 * itself: the page never fails because of AWS.
 */
class SystemHealth
{
    public const CACHE_KEY = 'system-health:reading';

    /** Five-minute steps over the last three hours. */
    private const PERIOD = 300;
    private const WINDOW = 3 * 3600;

    private const RECENT_ERRORS = 10;
    private const FAILED_JOBS_SHOWN = 5;
    private const MESSAGE_LENGTH = 200;
    /** How much of the end of each log file is read, and how many days back. */
    private const LOG_TAIL_BYTES = 1048576;
    private const LOG_FILES = 7;

    private const STATES = [
        'OK'                => ['ok', 'OK'],
        'ALARM'             => ['alarm', 'In alarm'],
        'INSUFFICIENT_DATA' => ['no_data', 'No data'],
    ];

    private const COMPARISONS = [
        'GreaterThanThreshold'          => 'above',
        'GreaterThanOrEqualToThreshold' => 'at or above',
        'LessThanThreshold'             => 'below',
        'LessThanOrEqualToThreshold'    => 'at or below',
    ];

    public function __construct(
        private ?CloudWatchClient $client = null,
        private ?string $logPath = null,
    ) {
    }

    /** The cached reading, read afresh once it is older than the cache time. */
    public function reading(): array
    {
        return Cache::remember(self::CACHE_KEY, (int) config('cloudwatch.cache_seconds', 300), fn () => $this->read());
    }

    /** Drops the cached reading, so the next one asks CloudWatch again. */
    public function forget(): void
    {
        Cache::forget(self::CACHE_KEY);
    }

    /** A fresh reading, not cached. */
    public function read(): array
    {
        $now = CarbonImmutable::now(config('app.timezone'));

        return array_merge(
            [
                'checked_at'    => $now->toIso8601String(),
                'checked_label' => $now->format('j M Y, g:i A'),
                'cache_minutes' => intdiv((int) config('cloudwatch.cache_seconds', 300), 60),
            ],
            $this->cloudWatch($now),
            [
                'failed_jobs'   => $this->failedJobs(),
                'recent_errors' => $this->recentErrors(),
            ],
        );
    }

    // ------------------------------------------------------------ CloudWatch

    private function cloudWatch(CarbonImmutable $now): array
    {
        $definitions = $this->metricDefinitions();

        if (!config('cloudwatch.enabled')) {
            return $this->notConnected('disabled', 'It is switched off for this copy of Ronda.', $definitions);
        }

        try {
            $client = $this->client();
            $alarms = $this->alarms($client);
            $metrics = $this->metrics($client, $definitions, $alarms, $now);
        } catch (Throwable $e) {
            Log::warning('System health: CloudWatch could not be read', [
                'error' => $e instanceof AwsException ? ($e->getAwsErrorCode() ?: $e->getMessage()) : $e->getMessage(),
            ]);

            return $this->notConnected('error', $this->explain($e), $definitions);
        }

        $counts = ['ok' => 0, 'alarm' => 0, 'no_data' => 0];
        foreach ($alarms as $alarm) {
            $counts[$alarm['state']]++;
        }

        return [
            'cloudwatch'   => ['connected' => true, 'reason' => null, 'message' => null],
            // What the alarm watches was only needed to match it to a tile.
            'alarms'       => array_map(fn ($alarm) => Arr::except($alarm, ['namespace', 'metric', 'dimensions']), $alarms),
            'alarm_counts' => $counts,
            'metrics'      => $metrics,
        ];
    }

    private function notConnected(string $reason, string $message, array $definitions): array
    {
        $metrics = [];
        foreach ($definitions as $key => $definition) {
            $metrics[] = $this->emptyMetric($key, $definition, false);
        }

        return [
            'cloudwatch'   => ['connected' => false, 'reason' => $reason, 'message' => $message],
            'alarms'       => [],
            'alarm_counts' => ['ok' => 0, 'alarm' => 0, 'no_data' => 0],
            'metrics'      => $metrics,
        ];
    }

    /** Why CloudWatch could not be read, in words an admin can act on. */
    private function explain(Throwable $e): string
    {
        if ($e instanceof CredentialsException) {
            return 'No AWS credentials were found. On the server they come from its instance role.';
        }

        $code = $e instanceof AwsException ? (string) $e->getAwsErrorCode() : '';

        if (in_array($code, ['AccessDenied', 'AccessDeniedException', 'UnauthorizedOperation'], true)) {
            return 'The server’s role isn’t allowed to read CloudWatch yet. It needs to describe alarms and read metric statistics.';
        }

        if (in_array($code, ['Throttling', 'ThrottlingException', 'RequestLimitExceeded'], true)) {
            return 'CloudWatch asked Ronda to slow down. Try Refresh in a minute.';
        }

        return 'CloudWatch didn’t answer. Try Refresh in a few minutes.';
    }

    protected function client(): CloudWatchClient
    {
        return $this->client ??= new CloudWatchClient([
            'region'  => config('cloudwatch.region'),
            'version' => '2010-08-01',
            // Fail fast instead of holding the page while AWS is unreachable.
            'http'    => ['connect_timeout' => 3, 'timeout' => 8],
            'retries' => 2,
        ]);
    }

    /** Ronda's alarms, the ones in alarm first. */
    private function alarms(CloudWatchClient $client): array
    {
        $result = $client->describeAlarms([
            'AlarmNamePrefix' => (string) config('cloudwatch.alarm_prefix', 'ronda-'),
            'MaxRecords'      => 100,
        ]);

        $alarms = [];
        foreach ($result['MetricAlarms'] ?? [] as $alarm) {
            [$state, $stateLabel] = self::STATES[$alarm['StateValue'] ?? ''] ?? self::STATES['INSUFFICIENT_DATA'];
            $kind = $this->kindOf($alarm['Namespace'] ?? null, $alarm['MetricName'] ?? null, $alarm['Dimensions'] ?? []);
            $since = isset($alarm['StateUpdatedTimestamp']) ? $this->time($alarm['StateUpdatedTimestamp']) : null;

            $alarms[] = [
                'name'        => (string) $alarm['AlarmName'],
                'label'       => $kind['label'] ?? $this->humanise((string) $alarm['AlarmName']),
                'state'       => $state,
                'state_label' => $stateLabel,
                'condition'   => $this->condition($alarm, $kind['unit'] ?? 'count'),
                'since'       => $since?->toIso8601String(),
                'since_label' => $since?->format('j M Y, g:i A'),
                'namespace'   => $alarm['Namespace'] ?? null,
                'metric'      => $alarm['MetricName'] ?? null,
                'dimensions'  => $this->dimensionMap($alarm['Dimensions'] ?? []),
            ];
        }

        $order = ['alarm' => 0, 'no_data' => 1, 'ok' => 2];
        usort($alarms, fn ($a, $b) => [$order[$a['state']], $a['label']] <=> [$order[$b['state']], $b['label']]);

        return $alarms;
    }

    /**
     * Every tile's last three hours (Claude tokens: since midnight), asked
     * for at once. Any failure rejects the lot, which the caller turns into
     * "not connected".
     */
    private function metrics(CloudWatchClient $client, array $definitions, array $alarms, CarbonImmutable $now): array
    {
        $end = $now->utc();
        $windowStart = $end->setTime((int) $end->format('H'), intdiv((int) $end->format('i'), 5) * 5)
            ->subSeconds(self::WINDOW - self::PERIOD);
        $todayStart = $now->startOfDay()->utc();

        $promises = [];
        foreach ($definitions as $key => $definition) {
            if ($definition['dimensions'] === null) {
                continue;
            }
            foreach ($definition['series'] as $index => $metricName) {
                $today = ($definition['window'] ?? null) === 'today';
                $promises["$key.$index"] = $client->getMetricStatisticsAsync([
                    'Namespace'  => $definition['namespace'],
                    'MetricName' => $metricName,
                    'Dimensions' => $this->dimensionList($definition['dimensions']),
                    'StartTime'  => ($today ? $todayStart : $windowStart)->toDateTimeImmutable(),
                    'EndTime'    => $end->toDateTimeImmutable(),
                    'Period'     => $today ? 3600 : self::PERIOD,
                    'Statistics' => [$definition['stat']],
                ]);
            }
        }

        $results = $promises ? Utils::all($promises)->wait() : [];

        $metrics = [];
        foreach ($definitions as $key => $definition) {
            if ($definition['dimensions'] === null) {
                $metrics[] = $this->emptyMetric($key, $definition, false);
                continue;
            }

            $today = ($definition['window'] ?? null) === 'today';
            $start = $today ? $todayStart : $windowStart;
            $step = $today ? 3600 : self::PERIOD;
            // 36 five-minute slots, or one per hour since midnight.
            $slots = $today
                ? intdiv($end->getTimestamp() - $start->getTimestamp(), $step) + 1
                : intdiv(self::WINDOW, self::PERIOD);

            // Each series lands in its slot; several series (tokens in and out) add up.
            $values = array_fill(0, $slots, null);
            $parts = [];
            foreach ($definition['series'] as $index => $metricName) {
                $partTotal = 0.0;
                foreach ($results["$key.$index"]['Datapoints'] ?? [] as $point) {
                    $slot = intdiv($this->time($point['Timestamp'])->getTimestamp() - $start->getTimestamp(), $step);
                    if ($slot < 0 || $slot >= $slots || !isset($point[$definition['stat']])) {
                        continue;
                    }
                    $value = (float) $point[$definition['stat']] * ($definition['scale'] ?? 1);
                    $values[$slot] = ($values[$slot] ?? 0) + $value;
                    $partTotal += $value;
                }
                $parts[$metricName] = $partTotal;
            }

            $metrics[] = $this->metric($key, $definition, $values, $start, $step, $parts, $alarms);
        }

        return $metrics;
    }

    private function metric(string $key, array $definition, array $values, CarbonImmutable $start, int $step, array $parts, array $alarms): array
    {
        $known = array_values(array_filter($values, fn ($value) => $value !== null));

        $value = match ($definition['summary']) {
            // Sums with no datapoints mean nothing happened: CloudWatch keeps no zeros.
            'total'  => array_sum($known),
            // The share of checks that passed; no checks, no figure.
            'uptime' => $known ? array_sum($known) / count($known) : null,
            default  => $known ? end($known) : null,
        };

        $tz = config('app.timezone');
        $labels = [];
        foreach (array_keys($values) as $slot) {
            $labels[] = $start->addSeconds($slot * $step)->setTimezone($tz)->format('g:i A');
        }

        return array_merge($this->emptyMetric($key, $definition, true), [
            'value'    => $value === null ? null : round((float) $value, 2),
            'points'   => array_map(fn ($point) => $point === null ? null : round($point, 2), $values),
            'labels'   => $labels,
            'parts'    => empty($definition['parts']) ? null : array_map(fn ($total) => round($total), array_values($parts)),
            'in_alarm' => $this->inAlarm($definition, $alarms),
        ]);
    }

    private function emptyMetric(string $key, array $definition, bool $connected): array
    {
        return [
            'key'        => $key,
            'label'      => $definition['label'],
            'icon'       => $definition['icon'],
            'unit'       => $definition['unit'],
            'summary'    => $definition['summary'],
            'window'     => $definition['window'] ?? 'hours',
            'set_up'     => $definition['dimensions'] !== null,
            'connected'  => $connected,
            'value'      => null,
            'points'     => [],
            'labels'     => [],
            'parts'      => null,
            'in_alarm'   => false,
        ];
    }

    /** Is any alarm on this tile's metric (same namespace, name and resource) in alarm? */
    private function inAlarm(array $definition, array $alarms): bool
    {
        foreach ($alarms as $alarm) {
            if ($alarm['state'] !== 'alarm'
                || $alarm['namespace'] !== $definition['namespace']
                || !in_array($alarm['metric'], $definition['series'], true)) {
                continue;
            }
            // An alarm on the same metric of another resource (the DLQ's backlog
            // vs the main queue's) belongs to another tile.
            $shared = array_intersect_key($alarm['dimensions'], $definition['dimensions']);
            if ($shared == array_intersect_key($definition['dimensions'], $shared)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The tiles, in the order they are shown. `dimensions` is null when the
     * resource isn't configured here (the tile then says "Not set up").
     */
    private function metricDefinitions(): array
    {
        $instance = config('cloudwatch.ec2_instance_id') ?: null;
        $database = config('cloudwatch.rds_instance') ?: null;
        $queue = (string) config('cloudwatch.queue');
        $deadLetters = (string) config('cloudwatch.dead_letter_queue');
        $agent = (string) config('cloudwatch.agent.namespace', 'CWAgent');
        $logs = (string) config('cloudwatch.log_namespace', 'Ronda');

        $agentDimensions = function (?string $raw) use ($instance): ?array {
            $parsed = self::parseDimensions($raw);

            return $parsed ?: ($instance ? ['InstanceId' => $instance] : null);
        };

        return [
            'server_cpu' => [
                'label' => 'Server CPU', 'icon' => 'mdi-chip', 'unit' => 'percent', 'summary' => 'latest',
                'namespace' => 'AWS/EC2', 'series' => ['CPUUtilization'], 'stat' => 'Average',
                'dimensions' => $instance ? ['InstanceId' => $instance] : null,
            ],
            'server_memory' => [
                'label' => 'Server memory', 'icon' => 'mdi-memory', 'unit' => 'percent', 'summary' => 'latest',
                'namespace' => $agent, 'series' => ['mem_used_percent'], 'stat' => 'Average',
                'dimensions' => $agentDimensions(config('cloudwatch.agent.memory_dimensions')),
            ],
            'server_disk' => [
                'label' => 'Server disk', 'icon' => 'mdi-harddisk', 'unit' => 'percent', 'summary' => 'latest',
                'namespace' => $agent, 'series' => ['disk_used_percent'], 'stat' => 'Maximum',
                'dimensions' => $agentDimensions(config('cloudwatch.agent.disk_dimensions')),
            ],
            'database_cpu' => [
                'label' => 'Database CPU', 'icon' => 'mdi-database-outline', 'unit' => 'percent', 'summary' => 'latest',
                'namespace' => 'AWS/RDS', 'series' => ['CPUUtilization'], 'stat' => 'Average',
                'dimensions' => $database ? ['DBInstanceIdentifier' => $database] : null,
            ],
            'database_storage' => [
                'label' => 'Database free space', 'icon' => 'mdi-database-check-outline', 'unit' => 'bytes', 'summary' => 'latest',
                'namespace' => 'AWS/RDS', 'series' => ['FreeStorageSpace'], 'stat' => 'Minimum',
                'dimensions' => $database ? ['DBInstanceIdentifier' => $database] : null,
            ],
            'jobs_waiting' => [
                'label' => 'Jobs waiting', 'icon' => 'mdi-tray-full', 'unit' => 'count', 'summary' => 'latest',
                'namespace' => 'AWS/SQS', 'series' => ['ApproximateNumberOfMessagesVisible'], 'stat' => 'Maximum',
                'dimensions' => $queue !== '' ? ['QueueName' => $queue] : null,
            ],
            'oldest_job' => [
                'label' => 'Oldest waiting job', 'icon' => 'mdi-timer-sand', 'unit' => 'seconds', 'summary' => 'latest',
                'namespace' => 'AWS/SQS', 'series' => ['ApproximateAgeOfOldestMessage'], 'stat' => 'Maximum',
                'dimensions' => $queue !== '' ? ['QueueName' => $queue] : null,
            ],
            'dead_letters' => [
                'label' => 'Jobs that gave up', 'icon' => 'mdi-tray-alert', 'unit' => 'count', 'summary' => 'latest',
                'namespace' => 'AWS/SQS', 'series' => ['ApproximateNumberOfMessagesVisible'], 'stat' => 'Maximum',
                'dimensions' => $deadLetters !== '' ? ['QueueName' => $deadLetters] : null,
            ],
            // The ronda-uptime Lambda opens https://ronda.asia/up every 5 minutes
            // and records 1 (up) or 0 (down): the share of checks that passed.
            'website_up' => [
                'label' => 'Website up', 'icon' => 'mdi-heart-pulse', 'unit' => 'percent', 'summary' => 'uptime',
                'namespace' => $logs, 'series' => ['WebsiteUp'], 'stat' => 'Average', 'scale' => 100,
                'dimensions' => [],
            ],
            // Every Lambda in the account (ronda-uptime and ronda-error-alerts), added up.
            'lambda_errors' => [
                'label' => 'Lambda errors', 'icon' => 'mdi-lambda', 'unit' => 'count', 'summary' => 'total',
                'namespace' => 'AWS/Lambda', 'series' => ['Errors'], 'stat' => 'Sum',
                'dimensions' => [],
            ],
            'app_errors' => [
                'label' => 'App errors', 'icon' => 'mdi-alert-circle-outline', 'unit' => 'count', 'summary' => 'total',
                'namespace' => $logs, 'series' => ['LaravelErrors'], 'stat' => 'Sum',
                'dimensions' => [],
            ],
            'claude_tokens' => [
                'label' => 'Claude tokens today', 'icon' => 'mdi-creation', 'unit' => 'count', 'summary' => 'total',
                'namespace' => $logs, 'series' => ['ClaudeInputTokens', 'ClaudeOutputTokens'], 'stat' => 'Sum',
                'dimensions' => [], 'window' => 'today', 'parts' => true,
            ],
        ];
    }

    /**
     * A readable name and unit for an alarm's metric. The alarm names are
     * the user's own, so the page names an alarm by what it watches.
     */
    private function kindOf(?string $namespace, ?string $metric, array $dimensions): ?array
    {
        $agent = (string) config('cloudwatch.agent.namespace', 'CWAgent');
        $logs = (string) config('cloudwatch.log_namespace', 'Ronda');
        $map = $this->dimensionMap($dimensions);
        $queue = $map['QueueName'] ?? null;

        return match ("$namespace/$metric") {
            'AWS/EC2/CPUUtilization'                     => ['label' => 'Server CPU', 'unit' => 'percent'],
            'AWS/EC2/StatusCheckFailed',
            'AWS/EC2/StatusCheckFailed_System',
            'AWS/EC2/StatusCheckFailed_Instance'         => ['label' => 'Server status check', 'unit' => 'count'],
            "$agent/mem_used_percent"                    => ['label' => 'Server memory', 'unit' => 'percent'],
            "$agent/disk_used_percent"                   => ['label' => 'Server disk', 'unit' => 'percent'],
            'AWS/RDS/CPUUtilization'                     => ['label' => 'Database CPU', 'unit' => 'percent'],
            'AWS/RDS/FreeStorageSpace'                   => ['label' => 'Database free space', 'unit' => 'bytes'],
            'AWS/SQS/ApproximateNumberOfMessagesVisible' => $queue === config('cloudwatch.dead_letter_queue')
                ? ['label' => 'Jobs that gave up', 'unit' => 'count']
                : ['label' => 'Jobs waiting', 'unit' => 'count'],
            'AWS/SQS/ApproximateAgeOfOldestMessage'      => ['label' => 'Oldest waiting job', 'unit' => 'seconds'],
            'AWS/Lambda/Errors'                          => ['label' => 'Lambda errors', 'unit' => 'count'],
            "$logs/WebsiteUp"                            => ['label' => 'Website up', 'unit' => 'count'],
            'AWS/CloudFront/5xxErrorRate'                => ['label' => 'Website server errors', 'unit' => 'percent'],
            "$logs/LaravelErrors"                        => ['label' => 'App errors', 'unit' => 'count'],
            default                                      => null,
        };
    }

    /** "Alerts when above 80% for 10 min". */
    private function condition(array $alarm, string $unit): ?string
    {
        $comparison = self::COMPARISONS[$alarm['ComparisonOperator'] ?? ''] ?? null;
        if ($comparison === null || !isset($alarm['Threshold'])) {
            return null;
        }

        $text = 'Alerts when ' . $comparison . ' ' . $this->formatValue((float) $alarm['Threshold'], $unit);

        $seconds = (int) ($alarm['Period'] ?? 0) * (int) ($alarm['EvaluationPeriods'] ?? 1);
        if ($seconds > 0) {
            $text .= ' for ' . $this->formatDuration($seconds);
        }

        return $text;
    }

    private function formatValue(float $value, string $unit): string
    {
        $number = fn (float $n) => rtrim(rtrim(number_format($n, 1, '.', ','), '0'), '.');

        return match ($unit) {
            'percent' => $number($value) . '%',
            'bytes'   => $number($value / 1073741824) . ' GB',
            'seconds' => $this->formatDuration((int) $value),
            default   => $number($value),
        };
    }

    private function formatDuration(int $seconds): string
    {
        if ($seconds < 60) {
            return $seconds . ' s';
        }
        if ($seconds < 3600 || $seconds % 3600 !== 0) {
            return round($seconds / 60) . ' min';
        }

        $hours = intdiv($seconds, 3600);

        return $hours . ($hours === 1 ? ' hour' : ' hours');
    }

    /** An alarm name nobody mapped, made readable: "ronda-site-down" → "Site down". */
    private function humanise(string $name): string
    {
        $prefix = (string) config('cloudwatch.alarm_prefix', 'ronda-');
        $words = Str::of($name)->after($prefix)->replace(['-', '_', '.'], ' ')->squish()->lower()->toString();
        $words = preg_replace_callback('/\b(cpu|ec2|rds|sqs|dlq|db|api|5xx)\b/', fn ($m) => strtoupper($m[1]), $words);

        return Str::ucfirst($words !== '' ? $words : $name);
    }

    /** "InstanceId=i-0abc,path=/" → ['InstanceId' => 'i-0abc', 'path' => '/']. */
    public static function parseDimensions(?string $raw): array
    {
        $dimensions = [];
        foreach (explode(',', (string) $raw) as $pair) {
            [$name, $value] = array_pad(explode('=', $pair, 2), 2, '');
            if (trim($name) !== '' && trim($value) !== '') {
                $dimensions[trim($name)] = trim($value);
            }
        }

        return $dimensions;
    }

    private function dimensionList(array $dimensions): array
    {
        $list = [];
        foreach ($dimensions as $name => $value) {
            $list[] = ['Name' => $name, 'Value' => (string) $value];
        }

        return $list;
    }

    private function dimensionMap(array $dimensions): array
    {
        $map = [];
        foreach ($dimensions as $dimension) {
            if (isset($dimension['Name'])) {
                $map[$dimension['Name']] = (string) ($dimension['Value'] ?? '');
            }
        }

        return $map;
    }

    /** A CloudWatch time (the SDK's DateTimeResult, or a string) in the app's time zone. */
    private function time(mixed $value): CarbonImmutable
    {
        $time = $value instanceof DateTimeInterface
            ? CarbonImmutable::instance($value)
            : CarbonImmutable::parse((string) $value);

        return $time->setTimezone(config('app.timezone'));
    }

    // ------------------------------------------------------- Ronda's own data

    /** How many jobs ran out of tries, and the newest few. */
    private function failedJobs(): array
    {
        try {
            $count = DB::table('failed_jobs')->count();
            $recent = DB::table('failed_jobs')
                ->orderByDesc('failed_at')
                ->orderByDesc('id')
                ->limit(self::FAILED_JOBS_SHOWN)
                ->get(['id', 'payload', 'exception', 'failed_at']);
        } catch (Throwable $e) {
            Log::warning('System health: failed jobs could not be read', ['error' => $e->getMessage()]);

            return ['available' => false, 'count' => 0, 'recent' => []];
        }

        $tz = config('app.timezone');

        return [
            'available' => true,
            'count'     => $count,
            'recent'    => $recent->map(fn ($job) => [
                'id'       => $job->id,
                'job'      => $this->jobName($job->payload),
                'error'    => $this->firstLine((string) $job->exception, true),
                'at_label' => $job->failed_at
                    ? CarbonImmutable::parse($job->failed_at, $tz)->format('j M Y, g:i A')
                    : null,
            ])->all(),
        ];
    }

    /** "App\Jobs\FirebaseNotification" → "Firebase notification". */
    private function jobName(?string $payload): string
    {
        $data = json_decode((string) $payload, true);
        $class = (string) ($data['displayName'] ?? $data['job'] ?? '');
        $class = Str::before($class, '@');

        if ($class === '') {
            return 'Unnamed job';
        }

        return Str::ucfirst(Str::lower(Str::headline(class_basename($class))));
    }

    /**
     * The newest error entries in the daily log files (laravel-YYYY-MM-DD.log),
     * newest first: the first line of each only, never its stack trace.
     */
    private function recentErrors(): array
    {
        try {
            $files = glob(rtrim($this->logPath ?? storage_path('logs'), '/\\') . DIRECTORY_SEPARATOR . 'laravel-*.log') ?: [];
            rsort($files);

            $errors = [];
            foreach (array_slice($files, 0, self::LOG_FILES) as $file) {
                $errors = array_merge($errors, array_reverse($this->errorsIn($file)));
                if (count($errors) >= self::RECENT_ERRORS) {
                    break;
                }
            }

            return array_slice($errors, 0, self::RECENT_ERRORS);
        } catch (Throwable $e) {
            Log::warning('System health: the log files could not be read', ['error' => $e->getMessage()]);

            return [];
        }
    }

    /** The last error entries in one file, oldest first. */
    private function errorsIn(string $file): array
    {
        $handle = @fopen($file, 'rb');
        if ($handle === false) {
            return [];
        }

        $size = (int) @filesize($file);
        if ($size > self::LOG_TAIL_BYTES) {
            fseek($handle, -self::LOG_TAIL_BYTES, SEEK_END);
            fgets($handle); // the cut-off part of a line
        }

        $tz = config('app.timezone');
        $errors = [];
        while (($line = fgets($handle)) !== false) {
            if (!preg_match('/^\[(\d{4}-\d{2}-\d{2}[T ]\d{2}:\d{2}:\d{2})[^\]]*\]\s+[\w.\-]+\.(ERROR|CRITICAL|ALERT|EMERGENCY):\s?(.*)$/', rtrim($line, "\r\n"), $m)) {
                continue;
            }

            $at = CarbonImmutable::parse($m[1], $tz);
            $errors[] = [
                'at'       => $at->toIso8601String(),
                'at_label' => $at->format('j M Y, g:i A'),
                'level'    => $m[2] === 'ERROR' ? 'Error' : Str::ucfirst(Str::lower($m[2])),
                'message'  => $this->firstLine($m[3]),
            ];

            if (count($errors) > self::RECENT_ERRORS) {
                array_shift($errors);
            }
        }
        fclose($handle);

        return $errors;
    }

    /**
     * The readable part of a log message or exception: its first line,
     * without the JSON context, the exception's class and file, cut short.
     */
    private function firstLine(string $text, bool $exception = false): string
    {
        $line = trim(strtok($text, "\r\n") ?: '');

        // Laravel puts the context after the message: ' {"exception":"[object] ..."}'.
        $line = preg_replace('/\s+(\{".*|\[\]|\{\})\s*$/', '', $line) ?? $line;

        if ($exception) {
            // "Some\Exception: message in /var/www/file.php:12" → "message".
            $line = preg_replace('/^[\w\\\\]+(Exception|Error)(\(code: [^)]*\))?:\s*/', '', $line) ?? $line;
            $line = preg_replace('/\s+in \S+:\d+$/', '', $line) ?? $line;
        }

        $line = $line !== '' ? $line : 'No message';

        return Str::limit($line, self::MESSAGE_LENGTH);
    }
}
