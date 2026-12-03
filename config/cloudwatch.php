<?php

/*
|--------------------------------------------------------------------------
| CloudWatch, for the admin System health page
|--------------------------------------------------------------------------
|
| App\Services\Cloud\SystemHealth reads Ronda's alarms and a few metrics
| from Amazon CloudWatch with the server's instance role (no keys here).
| It needs cloudwatch:DescribeAlarms and cloudwatch:GetMetricStatistics on
| the ronda-server role. Leave CLOUDWATCH_ENABLED off anywhere without that
| role (local, tests): the page then says CloudWatch isn't connected and
| still shows failed jobs and the log's recent errors.
|
*/

return [

    'enabled' => (bool) env('CLOUDWATCH_ENABLED', false),

    'region' => env('AWS_DEFAULT_REGION', 'ap-southeast-2'),

    // The web server (EC2) and the database (RDS). A metric whose resource
    // isn't set here is shown as "Not set up" and never asked for.
    'ec2_instance_id' => env('CLOUDWATCH_EC2_INSTANCE_ID'),
    'rds_instance'    => env('CLOUDWATCH_RDS_INSTANCE'),

    // The CloudWatch agent's memory and disk metrics. Their dimensions follow
    // the agent's config: with append_dimensions {"InstanceId": "${aws:InstanceId}"}
    // and aggregation_dimensions [["InstanceId"]] the default (InstanceId only)
    // matches. Otherwise give them as "Name=value,Name=value", for example
    // CLOUDWATCH_DISK_DIMENSIONS="InstanceId=i-0abc,path=/,device=nvme0n1p1,fstype=ext4".
    'agent' => [
        'namespace'         => env('CLOUDWATCH_AGENT_NAMESPACE', 'CWAgent'),
        'memory_dimensions' => env('CLOUDWATCH_MEMORY_DIMENSIONS'),
        'disk_dimensions'   => env('CLOUDWATCH_DISK_DIMENSIONS'),
    ],

    // The job queue and its dead-letter queue (SQS).
    'queue'             => env('CLOUDWATCH_QUEUE', 'ronda-jobs'),
    'dead_letter_queue' => env('CLOUDWATCH_DEAD_LETTER_QUEUE', 'ronda-jobs-dlq'),

    // Only alarms whose names start with this are shown.
    'alarm_prefix' => env('CLOUDWATCH_ALARM_PREFIX', 'ronda-'),

    // Ronda's own metrics: the log metric filters (LaravelErrors,
    // ClaudeInputTokens, ClaudeOutputTokens) and the uptime check (WebsiteUp).
    'log_namespace' => env('CLOUDWATCH_LOG_NAMESPACE', 'Ronda'),

    // How long one reading is kept. Refresh on the page clears it.
    'cache_seconds' => 300,

    // The page's demo tools (App\Services\Cloud\DemoTools): set off the alerts
    // on purpose, to show them working. Admins only; each ends by itself. A
    // demo outage makes /up answer "down" for this many minutes.
    'demo_tools'          => (bool) env('CLOUDWATCH_DEMO_TOOLS', true),
    'demo_outage_minutes' => 10,

];
