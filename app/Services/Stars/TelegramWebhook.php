<?php

namespace App\Services\Stars;

use DomainException;
use Illuminate\Support\Facades\Http;
use Throwable;

final class TelegramWebhook
{
    private function call(string $method, array $body = []): mixed
    {
        $token = config('stars.token');
        if (! is_string($token) || ! preg_match('/^[0-9]+:[a-zA-Z0-9_-]+$/D', $token)) {
            throw new DomainException('Перевірте STARS_BOT_TOKEN.');
        }
        try {
            $response = Http::asJson()->connectTimeout(3)->timeout(8)->withoutRedirecting()
                ->post("https://api.telegram.org/bot{$token}/{$method}", $body);
            if ($response->successful() && $response->json('ok') === true) {
                return $response->json('result');
            }
        } catch (Throwable) {
            // Client exceptions can include the token in the URL. Never chain or log them.
        }
        throw new DomainException("Telegram не підтвердив $method. Перевірте стан перед повтором.");
    }

    private function info(): array
    {
        $info = $this->call('getWebhookInfo');
        if (! is_string($info['url'] ?? null) || ! is_int($info['pending_update_count'] ?? null)) {
            throw new DomainException('Неповна відповідь getWebhookInfo.');
        }

        return $info;
    }

    public function identifyTester(callable $prompt): int
    {
        if (! config('stars.lab') || config('stars.lab_chat') !== 0 || config('stars.outbound')) {
            throw new DomainException('Доступно лише для нового тестового бота без одержувача й доставки.');
        }
        $info = $this->inspect();
        if ($info['webhook'] !== '' || strcasecmp($info['username'], config('stars.username')) !== 0) {
            throw new DomainException('Перевірте ім’я нового бота та відсутність webhook.');
        }
        $challenge = 'test-'.bin2hex(random_bytes(8));
        if (! $prompt($info['username'], $challenge)) {
            throw new DomainException('Скасовано.');
        }
        $updates = $this->call('getUpdates', ['timeout' => 0]);
        foreach ($updates as $update) {
            $message = $update['message'] ?? [];
            $id = $message['from']['id'] ?? null;
            if (($message['text'] ?? null) === $challenge && ($message['chat']['type'] ?? null) === 'private'
                && is_int($id) && $id > 0 && ($message['chat']['id'] ?? null) === $id) {
                // Acknowledge only up to the challenge on the new bot before webhook registration.
                $this->call('getUpdates', ['offset' => $update['update_id'] + 1, 'timeout' => 0]);

                return $id;
            }
        }
        throw new DomainException('Код не знайдено. Повторіть команду з новим кодом.');
    }

    public function inspect(bool $checkTarget = false): array
    {
        $me = $this->call('getMe');
        $username = $me['username'] ?? '';
        if (($me['is_bot'] ?? null) !== true || ! is_string($username) || ! preg_match('/^[a-zA-Z0-9_]{1,32}$/D', $username)) {
            throw new DomainException('Не вдалося визначити бота.');
        }
        $info = $this->info();
        $key = config('stars.bot');
        $root = rtrim(config('app.url'), '/');
        if (! is_string($key) || ! preg_match('/^[a-zA-Z0-9_-]{1,48}$/D', $key) || ! preg_match('~^https://[a-z0-9.-]+$~D', $root)
            || in_array($key, [config('stars.webhook'), config('stars.activation')], true)
            || ! filter_var($root, FILTER_VALIDATE_URL)) {
            throw new DomainException('Перевірте HTTPS APP_URL і публічний STARS_BOT_KEY.');
        }
        $target = $root.route('stars.webhook', ['botKey' => $key], false);
        $current = $info['url'];
        $error = strtolower((string) ($info['last_error_message'] ?? ''));
        $status = [
            'environment' => app()->environment(), 'username' => $username, 'target' => $target,
            // A legacy URL may have a token in its path or query.
            'webhook' => $current === '' || $current === $target ? $current : 'other (hidden)',
            'pending' => $info['pending_update_count'],
            'last_error_utc' => isset($info['last_error_date']) ? gmdate('c', $info['last_error_date']) : null,
            'last_error' => match (true) {
                $error === '' => null,
                str_contains($error, 'ssl'), str_contains($error, 'certificate') => 'TLS',
                str_contains($error, 'timed out'), str_contains($error, 'timeout') => 'timeout',
                str_contains($error, 'response') => 'HTTP response',
                default => 'delivery error',
            },
        ];
        if ($checkTarget) {
            $secret = config('stars.webhook');
            if (! config('stars.enabled') || strcasecmp($username, (string) config('stars.username')) !== 0
                || ! is_string($secret) || ! preg_match('/^[a-zA-Z0-9_-]{1,256}$/D', $secret)
                || $secret === config('stars.activation')
                || $target !== $root.(config('stars.lab') ? '/stars-test' : '/stars')."/bot/$key/webhook"
                || route('stars.webhook', ['botKey' => $key]) !== $target
                || (app()->isProduction() !== in_array($root, ['https://cherry.camp', 'https://run.cherry.camp'], true))) {
                throw new DomainException('Звірте середовище, маршрут, STARS_ENABLED, STARS_BOT_USERNAME і окремий секрет.');
            }
            if ($current !== '' && $current !== $target) {
                throw new DomainException('Бот уже має інший webhook. Потрібне погоджене перемикання.');
            }
            if ($status['pending'] !== 0) {
                throw new DomainException('Спочатку звірте необроблені оновлення.');
            }
        }

        return $status;
    }

    public function register(callable $confirm): void
    {
        $status = $this->inspect(true);
        if (! $confirm($status)) {
            throw new DomainException('Зміну скасовано.');
        }
        $info = $this->info();
        if ($info['url'] !== $status['webhook'] || $info['pending_update_count'] !== 0) {
            throw new DomainException('Стан Telegram змінився. Повторіть звірку.');
        }
        $result = $this->call('setWebhook', [
            'url' => $status['target'], 'secret_token' => config('stars.webhook'),
            'allowed_updates' => ['message'], 'drop_pending_updates' => false,
        ]);
        if ($result !== true || $this->info()['url'] !== $status['target']) {
            throw new DomainException('Реєстрацію не підтверджено. Перевірте стан webhook.');
        }
    }
}
