<?php

namespace App\Http\Controllers;

use App\Services\Cloud\DemoTools;
use App\Services\Cloud\SystemHealth;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Inertia\Inertia;

/**
 * Admin → System health: Ronda's CloudWatch alarms and metrics, the failed
 * jobs and the newest errors in the server's log (App\Services\Cloud\SystemHealth).
 */
class SystemHealthController extends Controller
{
    /** Refreshes each admin may ask for a minute; each one costs a dozen CloudWatch calls. */
    private const REFRESHES_PER_MINUTE = 3;

    /** Demo tool presses each admin may make a minute: enough for a viva, not for a stuck finger. */
    private const DEMOS_PER_MINUTE = 6;

    public function index(SystemHealth $health)
    {
        if (!Auth::guard('web')->user()->can('system_health')) {
            return $this->accessError();
        }

        return Inertia::render('Admin/SystemHealth', [
            'health' => $health->reading(),
            // Read fresh each time: whether a demo outage is running changes by the minute.
            'demo'   => app(DemoTools::class)->state(),
        ]);
    }

    /** Demo tools: one error line in the log, for the error email and the LaravelErrors alarm. */
    public function demoError(Request $request, DemoTools $demo, SystemHealth $health)
    {
        if ($refused = $this->refuseDemo($request)) {
            return $refused;
        }

        $demo->logError($request->user());
        // So the page's recent errors show it straight away.
        $health->forget();

        return redirect()->route('systemHealth.index')
            ->with('success', 'Logged a test error. The error email arrives within about a minute, and ronda-laravel-errors goes off within about two.');
    }

    /** Demo tools: /up answers "down" for a few minutes, while the site keeps working. */
    public function demoOutage(Request $request, DemoTools $demo)
    {
        if ($refused = $this->refuseDemo($request)) {
            return $refused;
        }

        $until = $demo->startOutage($request->user());

        return redirect()->route('systemHealth.index')
            ->with('success', 'The uptime check now fails until ' . $until->setTimezone(config('app.timezone'))->format('g:i A')
                . '. Press Test twice on ronda-uptime, or wait for its 5-minute schedule, for the "Ronda is down" email.');
    }

    public function demoOutageEnd(Request $request, DemoTools $demo)
    {
        if ($refused = $this->refuseDemo($request)) {
            return $refused;
        }

        $demo->endOutage($request->user());

        return redirect()->route('systemHealth.index')
            ->with('success', 'Demo outage ended. The next uptime check passes and sends "Ronda is back up".');
    }

    /** Demo tools: a job that fails on purpose, through SQS to the worker and into Failed jobs. */
    public function demoFailingJob(Request $request, DemoTools $demo)
    {
        if ($refused = $this->refuseDemo($request)) {
            return $refused;
        }

        if (!DemoTools::hasQueue()) {
            return redirect()->route('systemHealth.index')
                ->with('error', 'Jobs run inside the request here (QUEUE_CONNECTION=sync), so there is no queue to show.');
        }

        $demo->queueFailingJob();

        return redirect()->route('systemHealth.index')
            ->with('success', 'Queued a job that fails on purpose. The worker tries it three times over about half a minute, then it appears under Failed jobs: press Refresh.');
    }

    /** Admins only, only while the tools are on, and not twice in a breath. */
    private function refuseDemo(Request $request)
    {
        if (!Auth::guard('web')->user()->can('system_health')) {
            return $this->accessError();
        }

        abort_unless(DemoTools::enabled(), 404);

        $key = 'system-health-demo:' . $request->user()->id;
        if (RateLimiter::tooManyAttempts($key, self::DEMOS_PER_MINUTE)) {
            return redirect()->route('systemHealth.index')
                ->with('error', 'That was a moment ago. Try again in ' . RateLimiter::availableIn($key) . ' seconds.');
        }
        RateLimiter::hit($key, 60);

        return null;
    }

    /** Drops the cached reading so the page asks CloudWatch again. */
    public function refresh(Request $request, SystemHealth $health)
    {
        if (!Auth::guard('web')->user()->can('system_health')) {
            return $this->accessError();
        }

        $key = 'system-health-refresh:' . $request->user()->id;

        if (RateLimiter::tooManyAttempts($key, self::REFRESHES_PER_MINUTE)) {
            $seconds = RateLimiter::availableIn($key);

            return redirect()->route('systemHealth.index')
                ->with('error', "Ronda checked a moment ago. Try again in {$seconds} " . ($seconds === 1 ? 'second.' : 'seconds.'));
        }

        RateLimiter::hit($key, 60);
        $health->forget();

        return redirect()->route('systemHealth.index')->with('success', 'Checked again just now.');
    }

    private function accessError()
    {
        $response['title']      = trans('translation.access_error');
        $response['message'][0] = trans('translation.access_error_msg');
        $response['message'][1] = trans('translation.check_with_ur_superior');

        return Inertia::render('Errors/CustomError', compact('response'));
    }
}
