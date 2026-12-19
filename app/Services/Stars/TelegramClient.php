<?php

namespace App\Services\Stars;

use Illuminate\Support\Facades\Http;
use Throwable;

final class TelegramClient
{
    public function reply(int $chat, array $result): void
    {
        if (! config('stars.outbound')) {
            return;
        }
        [$class, $student, $mode] = $result;
        $body = ['chat_id' => $chat];
        if (! $student) {
            $body['text'] = $mode === 'start' ? 'Введи код активації.' : 'Код недійсний. Перевір його або звернися до вчителя.';
        } else {
            $app = ['text' => 'Мій кабінет', 'web_app' => ['url' => rtrim(config('app.url'), '/').route('stars.app', [], false)]];
            if ($mode === 'menu') {
                $this->send('setChatMenuButton', $body + ['menu_button' => ['type' => 'web_app'] + $app]);
                $this->send('sendMessage', $body + ['text' => 'Вітаємо у Stars!', 'reply_markup' => [
                    'keyboard' => [['Мій баланс', 'Мій кабінет']], 'resize_keyboard' => true, 'is_persistent' => true,
                ]]);
            }
            SemesterService::ensureCurrent();
            $body['text'] = \Illuminate\Support\Facades\DB::transaction(function () use ($class, $student) {
                if (SemesterService::drawing($class, $student->id)) {
                    return 'Триває розіграш';
                }
                $sums = SemesterService::balance($class, $class->activeStudents()->find($student->id));

                return "Мій баланс — {$sums['balance']} ⭐\nЗ нього доступно на квитки в цьому семестрі — {$sums['available']} ⭐";
            });
            $body['reply_markup'] = ['inline_keyboard' => [[$app]]];
        }
        $this->send('sendMessage', $body);
    }

    public function deliver(array $body): array
    {
        $result = $this->send('sendMessage', $body);
        if ($result['status'] === 'sent' && ! is_int($result['telegram_message_id'])) {
            return ['status' => 'unknown', 'error_code' => 'missing_message_id'];
        }

        return $result;
    }

    private function send(string $method, array $body): array
    {
        if (! Lab\Environment::allows($body['chat_id'] ?? null)) {
            return ['status' => 'failed', 'error_code' => 'test_recipient_blocked'];
        }
        $token = config('stars.token');
        abort_unless($token && in_array($method, ['sendMessage', 'setChatMenuButton'], true), 503);
        try {
            $response = Http::asJson()->connectTimeout(3)->timeout(8)->withoutRedirecting()
                ->post("https://api.telegram.org/bot{$token}/{$method}", $body);
            if ($response->successful() && $response->json('ok') === true) {
                return ['status' => 'sent', 'telegram_message_id' => $response->json('result.message_id')];
            }
            if ($response->json('error_code') === 429 && $response->json('ok') === false) {
                return ['status' => 'ready', 'error_code' => 'rate_limit', 'retry' => max(1, (int) $response->json('parameters.retry_after', 60))];
            }
            if ($response->clientError() && $response->json('ok') === false) {
                return ['status' => 'failed', 'error_code' => 'http_'.$response->status()];
            }
        } catch (Throwable) {
            // Never propagate a client exception containing the bot URL.
        }
        logger()->warning('Stars Telegram delivery failed', ['method' => $method]);

        return ['status' => 'unknown', 'error_code' => 'no_confirmation'];
    }
}
