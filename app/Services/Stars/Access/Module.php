<?php

namespace App\Services\Stars\Access;

use App\Services\Stars\StarsClock;
use Closure;
use Illuminate\Http\Request;

final class Module
{
    public function handle(Request $request, Closure $next)
    {
        abort_unless(config('stars.enabled'), 404);
        abort_unless($request->secure(), 403);
        if ($request->is('stars/api/*')) {
            $request->headers->set('Accept', 'application/json');
        }
        if ($request->is('stars/admin*') && $request->bearerToken()) {
            abort(403);
        }
        if ($request->is('stars/app', 'stars/mini/*', 'stars/bot/*')) {
            abort_unless(config('stars.students'), 404);
            if (! $request->is('stars/bot/*') && ($resume = StarsClock::resume())) {
                $body = ['code' => 'maintenance', 'message' => 'Оновлюємо Stars до 00:15 за Києвом.',
                    'resume_at' => $resume->toIso8601String(), 'request_id' => (string) \Illuminate\Support\Str::uuid()];
                $headers = ['Retry-After' => $resume->timestamp - StarsClock::now()->timestamp, 'Cache-Control' => 'no-store'];

                return $request->is('stars/app') ? response($body['message'], 503, $headers)
                    : response()->json($body, 503, $headers);
            }
        }
        $response = $next($request);
        $response->headers->set('Cache-Control', 'private, no-store');

        return $response;
    }
}
