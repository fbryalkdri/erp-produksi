<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

class LogRequests
{
    /**
     * Record every page visit and form action in the daily log (storage/logs/laravel-YYYY-MM-DD.log) so each day
     * can be traced: who, what, the result, and how long it took. Form contents are never written.
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $started = microtime(true);
        $response = $next($request);
        if ($request->routeIs('session.activity')) {
            return $response;
        }

        try {
            $user = $request->user();
            Log::info('aktivitas', [
                'user' => $user ? $user->id.' '.$user->name : 'tamu',
                'method' => $request->method(),
                'path' => '/'.ltrim($request->path(), '/'),
                'route' => $request->route()?->getName(),
                'status' => $response->getStatusCode(),
                'ms' => (int) round((microtime(true) - $started) * 1000),
                'ip' => $request->ip(),
            ]);
        } catch (Throwable) {
            // Logging must never break the page.
        }

        return $response;
    }
}
