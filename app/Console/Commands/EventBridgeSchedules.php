<?php

namespace App\Console\Commands;

use App\Queue\ScheduledCommand;
use Illuminate\Console\Command;

/**
 * Prints the Amazon EventBridge Scheduler schedules to create, one per timed
 * command, with the message each sends to the SQS queue, so the console
 * steps can be copied rather than typed.
 */
class EventBridgeSchedules extends Command
{
    protected $signature = 'eventbridge:schedules';

    protected $description = 'Print the EventBridge schedules that start the timed commands through SQS';

    public function handle(): int
    {
        $this->line('Create each one in EventBridge Scheduler: recurring, cron-based, flexible time window off,');
        $this->line('time zone ' . config('app.timezone') . ', target Amazon SQS SendMessage to the ronda-jobs queue,');
        $this->line('with this JSON as the message body.');
        $this->newLine();

        foreach (ScheduledCommand::SCHEDULES as $name => [$command, $expression]) {
            $this->info($name);
            $this->line('  Command:  ' . $command);
            $this->line('  Schedule: ' . $expression);
            $this->line('  Message:  ' . ScheduledCommand::message($command));
            $this->newLine();
        }

        $this->line('Then set SCHEDULE_SOURCE=eventbridge in .env, run php artisan config:cache, and remove the schedule:run line from crontab.');

        return self::SUCCESS;
    }
}
