<?php

namespace App\Console;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Console\Kernel as ConsoleKernel;

class Kernel extends ConsoleKernel
{
    /**
     * The Artisan commands provided by your application.
     *
     * @var array
     */
    protected $commands = [
        //
    ];

    /**
     * Define the application's command schedule.
     *
     * @param  \Illuminate\Console\Scheduling\Schedule  $schedule
     * @return void
     */
    protected function schedule(Schedule $schedule)
    {
        // With SCHEDULE_SOURCE=eventbridge, Amazon EventBridge Scheduler starts
        // these through SQS (App\Queue\ScheduledCommand, same times), so the
        // server's own scheduler leaves them alone and nothing runs twice.
        if (config('ife.schedule_source') === 'eventbridge') {
            return;
        }

        // Attachments upload before a form is submitted, so abandoning a
        // half-filled form leaves the bytes behind with nothing pointing at them.
        $schedule->command('form:clear-orphan-uploads')->dailyAt('01:45');
        // Morning briefing for managers on the dashboard.
        $schedule->command('digest:daily')->dailyAt('07:00');
        // Flags tasks at risk / overdue and pushes the new ones to managers.
        $schedule->command('tasks:check-risk')->hourly();
        // No timed area refresh: nearby places are looked up only when someone
        // adds an outlet or moves its pin, since every lookup is paid for.
    }

    /**
     * Register the commands for the application.
     *
     * @return void
     */
    protected function commands()
    {
        $this->load(__DIR__.'/Commands');

        require base_path('routes/console.php');
    }
}
