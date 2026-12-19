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
    public static function render(Throwable $e, Request $request)
    {
        if (! $request->is('stars/*')) {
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
        $body = ['code' => $code, 'message' => $message, 'request_id' => (string) Str::uuid()];
        if ($request->is('stars/admin/*') && ! $request->expectsJson() && in_array($status, [409, 422], true) && $request->hasSession()) {
            return redirect()->route('stars.admin')->withErrors([$message]);
        }

        return response()->json($body, $status, ['Cache-Control' => 'no-store']);
    }
}
