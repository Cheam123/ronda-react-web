<?php

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * GET /up: is Ronda working? The ronda-uptime Lambda opens it through
 * CloudFront every five minutes, the way a visitor would.
 *
 *   200 {"status":"ok"}           Laravel runs and the database answers
 *   200 {"status":"maintenance"}  a deploy is under way (php artisan down)
 *   503 {"status":"down"}         the database didn't answer
 *
 * Registered outside the web group (RouteServiceProvider), so a check starts
 * no session, and allowed through maintenance mode, so a deploy isn't
 * mistaken for an outage. It says nothing about what failed or why.
 */
class HealthController extends Controller
{
    public function __invoke(): JsonResponse
    {
        if (app()->isDownForMaintenance()) {
            return $this->answer('maintenance', 200);
        }

        try {
            DB::select('select 1');
        } catch (Throwable $e) {
            Log::warning('Health check: the database did not answer', ['error' => $e->getMessage()]);

            return $this->answer('down', 503);
        }

        return $this->answer('ok', 200);
    }

    private function answer(string $status, int $code): JsonResponse
    {
        return response()->json(['status' => $status], $code)->header('Cache-Control', 'no-store');
    }
}
