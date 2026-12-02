<?php

namespace App\Http\Controllers;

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

    public function index(SystemHealth $health)
    {
        if (!Auth::guard('web')->user()->can('system_health')) {
            return $this->accessError();
        }

        return Inertia::render('Admin/SystemHealth', [
            'health' => $health->reading(),
        ]);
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
