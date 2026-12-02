<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Context;

/**
 * Puts the page being served on every log line written during the request,
 * as {"url":"GET /lead/view/3"} at the end of the line. The ronda-error-alerts
 * Lambda quotes it, so an error email says which page failed. Only the
 * method and path: query strings can carry tokens or search words.
 */
class AddRequestContext
{
    public function handle(Request $request, Closure $next)
    {
        Context::add('url', $request->method() . ' /' . ltrim($request->path(), '/'));

        return $next($request);
    }
}
