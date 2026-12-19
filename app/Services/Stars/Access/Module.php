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
        $mini = $request->is('stars/app', 'stars/mini/*');
        if ($mini || $request->is('stars/bot/*')) {
            abort_unless(config('stars.students'), 404);
        }
        if ($mini) {
            \App\Services\Stars\GameWeek::ensure();
        }
        $response = $mini && StarsClock::resume() ? null : $next($request);
        if ($mini && (! $response || StarsClock::resume())) {
            $resume = StarsClock::resume() ?? StarsClock::now()->addSecond();
            $body = ['code' => 'maintenance', 'message' => 'Оновлюємо Stars до 00:15 за Києвом.',
                'resume_at' => $resume->toIso8601String(), 'request_id' => (string) \Illuminate\Support\Str::uuid()];
            $headers = ['Retry-After' => max(1, $resume->timestamp - StarsClock::now()->timestamp), 'Cache-Control' => 'no-store'];

            return $request->is('stars/app') ? response($body['message'], 503, $headers)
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
