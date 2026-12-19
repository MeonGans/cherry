<?php

namespace App\Services\Stars\Access;

use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

final class StarsErrors
{
    public static function requestId(Request $request): string
    {
        if (! $request->attributes->has('stars_request_id')) {
            $request->attributes->set('stars_request_id', (string) Str::uuid());
        }

        return $request->attributes->get('stars_request_id');
    }

    public static function render(Throwable $e, Request $request)
    {
        if (! $request->is('stars/*', 'stars-test/*') || $request->is('stars-test/login')) {
            return null;
        }
        $status = match (true) {
            $e instanceof AuthenticationException => 401,
            $e instanceof ValidationException => 422,
            $e instanceof HttpExceptionInterface => $e->getStatusCode(),
            default => 500,
        };
        [$code, $message] = match ($status) {
            401 => ['unauthorized', 'Повторіть вхід.'],
            403 => ['forbidden', 'Бракує прав доступу.'],
            404 => ['not_found', 'Запис недоступний.'],
            409 => ['conflict', 'Дані змінилися. Оновіть сторінку й повторіть звірку.'],
            419 => ['expired', 'Сесія закінчилась. Оновіть сторінку.'],
            422 => ['invalid', 'Перевірте поля, склад класу, курси та формат даних.'],
            429 => ['rate_limit', 'Забагато спроб. Спробуйте пізніше.'],
            default => ['unavailable', 'Stars тимчасово недоступний.'],
        };
        if ($status === 409 && $e->getMessage() === 'wheel_empty') {
            $code = 'wheel_empty';
            $message = 'Для цього квитка немає доступних призів. Поповніть запас або завершіть подію.';
        }
        if ($status === 422 && $request->routeIs('stars.import') && preg_match('/^student:(\d+)$/D', $e->getMessage(), $row)) {
            $message = "Перевірте рядок №{$row[1]}, відповідність колонок і дублікати.";
        }
        if ($status === 422 && $e->getMessage() === 'chest_incomplete') {
            $message = 'Для скрині виберіть один активний аватар, одну рамку й один фон з графікою.';
        }
        if ($status === 422 && $e->getMessage() === 'stock_shortage') {
            $message = 'Перевірте залишок товару й резерв інших заходів.';
        }
        if ($request->routeIs('stars.design.*') && $e instanceof ValidationException) {
            $message = collect($e->errors())->flatten()->first();
        }
        $body = ['code' => $code, 'message' => $message, 'request_id' => self::requestId($request)];
        if ($request->is('stars/admin/*', 'stars-test/admin/*') && ! $request->expectsJson() && in_array($status, [409, 422], true) && $request->hasSession()) {
            if ($request->routeIs('stars.lab.run', 'stars.lab.snapshot')) {
                return redirect()->route('stars.lab')->withErrors([$message]);
            }
            if ($request->routeIs('stars.products.*')) {
                return redirect()->route('stars.products', $request->only('event'))->withErrors([$message]);
            }
            if ($request->routeIs('stars.week')) {
                return redirect()->route('stars.games')->withErrors(['Перевірте дату, режим і винагороду тижня.']);
            }
            if ($request->is('stars/admin/shop/*', 'stars-test/admin/shop/*')) {
                return redirect()->route('stars.shop')->withErrors([$status === 409 ? 'Перевірте ціни, повернення та перетин знижок.' : 'Перевірте товар, період і розмір знижки.']);
            }

            $route = match (true) {
                $request->routeIs('stars.import', 'stars.rebind', 'stars.pending') => 'stars.students',
                $request->routeIs('stars.decision', 'stars.grant') => 'stars.ledger',
                $request->routeIs('stars.file', 'stars.publish', 'stars.toggle') => 'stars.learning',
                $request->routeIs('stars.token') => 'stars.settings',
                $request->is('stars/admin/wheel/*', 'stars-test/admin/wheel/*') => $request->input('from') === 'settings' ? 'stars.settings' : 'stars.wheel',
                default => 'stars.admin',
            };

            return redirect()->route($route, $request->route('event') ? ['event' => $request->route('event')] : [])->withErrors([$message]);
        }

        return response()->json($body, $status, ['Cache-Control' => 'no-store']);
    }
}
