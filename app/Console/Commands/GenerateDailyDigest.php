<?php

namespace App\Console\Commands;

use App\Mail\DailyDigestMail;
use App\Models\DailyDigest;
use App\Models\User;
use App\Services\DailyDigestService;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Mail;

class GenerateDailyDigest extends Command
{
    protected $signature = 'digest:daily
        {--date= : Write the digest as of this date (Y-m-d) instead of today}
        {--no-email : Write the digest without emailing it}';

    protected $description = 'Write the manager daily digest (Claude, or the template without it), and email it when DIGEST_EMAIL is on';

    public function handle(DailyDigestService $digests): int
    {
        $now = $this->option('date') ? Carbon::parse($this->option('date'))->setTimeFrom(Carbon::now()) : Carbon::now();

        $digest = $digests->generate($now);

        $this->info('Digest for ' . $digest->digest_date->toDateString() . ' written by ' . $digest->source
            . ($digest->error ? ' (Claude error: ' . $digest->error . ')' : '') . '.');
        $this->line($digest->content);

        // Only today's scheduled digest goes out: a back-dated one is a rerun, not news.
        if (config('ife.digest.email') && !$this->option('no-email') && !$this->option('date')) {
            $this->email($digest);
        }

        return self::SUCCESS;
    }

    /** One email per active manager and admin, so nobody sees the others' addresses. */
    private function email(DailyDigest $digest): void
    {
        $recipients = User::query()
            ->whereIn('type', [User::TYPE_ADMIN, User::TYPE_MANAGER])
            ->where('status', 1)
            ->whereNotNull('email')
            ->where('email', '!=', '')
            ->get(['id', 'name', 'email']);

        foreach ($recipients as $user) {
            Mail::to($user)->queue(new DailyDigestMail($digest));
        }

        $this->info('Emailed to ' . $recipients->count() . ' ' . ($recipients->count() === 1 ? 'manager or admin' : 'managers and admins') . '.');
    }
}
