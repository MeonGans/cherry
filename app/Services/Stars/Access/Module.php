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
        if (config('stars.lab')) {
            abort_unless($request->getHost() === \App\Services\Stars\Lab\Environment::HOST && ! $request->is('stars-test/api/*'), 404);
        }
        if ($request->is('stars/api/*')) {
            $request->headers->set('Accept', 'application/json');
        }
        if ($request->is('stars/admin*', 'stars-test/admin*') && $request->bearerToken()) {
            abort(403);
        }
        $mini = $request->is('stars/app', 'stars/mini/*', 'stars-test/app', 'stars-test/mini/*');
        if ($mini) {
            abort_unless(config('stars.students'), 404);
            if (! $request->routeIs('stars.mini.classmates', 'stars.mini.preview')) {
                \App\Services\Stars\GameWeek::ensure();
            }
        }
        $response = $mini && StarsClock::resume() ? null : $next($request);
        if ($mini && (! $response || StarsClock::resume())) {
            $resume = StarsClock::resume() ?? StarsClock::now()->addSecond();
            $body = ['code' => 'maintenance', 'message' => 'Оновлюємо Stars до 00:15 за Києвом.',
                'resume_at' => $resume->toIso8601String(), 'request_id' => (string) \Illuminate\Support\Str::uuid()];
            $headers = ['Retry-After' => max(1, $resume->timestamp - StarsClock::now()->timestamp), 'Cache-Control' => 'no-store'];

            return $request->is('stars/app', 'stars-test/app') ? response($body['message'], 503, $headers)
                : response()->json($body, 503, $headers);
        }
        if ($mini) {
            $local = StarsClock::now()->setTimezone(StarsClock::kyiv());
            $response->headers->set('X-Stars-Now', $local->getTimestampMs());
            $response->headers->set('X-Stars-Break', $local->startOfWeek(1)->addWeek()->getTimestampMs());
        }
        $response->headers->set('Cache-Control', 'private, no-store');

        return $response;
    }
}
