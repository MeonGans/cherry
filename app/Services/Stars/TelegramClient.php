<?php

namespace App\Services\Stars;

use Illuminate\Support\Facades\Http;
use Throwable;

final class TelegramClient
{
    public const WELCOME = <<<'HTML'
        ⭐ <b>Ласкаво просимо до Stars!</b>

        Збирай зірки за навчання й особистий прогрес. Тут ти дізнаєшся про нові нарахування, а в кабінеті побачиш свій баланс і за що тобі дали зірки.

        <b>Що на тебе чекає в кабінеті?</b>

        🎨 <b>Магазин</b> — обирай аватари, рамки й фони за зірки та створюй свій образ.

        ✨ <b>Світлячки</b> — запам’ятовуй спалахи, повторюй їх у тому ж порядку й встановлюй власні рекорди.

        🎡 <b>Колесо фортуни</b> — обмінюй зірки на квитки та бери участь у розіграші призів.
        HTML;

    public const PIN = "🔑 <b>Відкрий свій кабінет</b>\n\nНадішли сюди свій <b>PIN-код активації</b> одним повідомленням.\n\nЩе не маєш коду? Попроси його у вчителя.";

    public const INVALID = "🔐 <b>Не вдалося активувати кабінет</b>\n\nПеревір PIN-код і надішли його ще раз. Великі й малі літери мають значення.\n\nЯкщо код не підходить, звернися до вчителя.";

    public const ACTIVATED = "🌟 <b>Твій кабінет готовий!</b>\n\nТепер тут з’являтимуться новини про твої зірки й нагороди. Обирай, які сповіщення отримувати, у кабінеті.";

    public const DRAWING = "🎡 <b>Триває розіграш</b>\n\nКолесо фортуни вже крутиться! Перевір баланс після оголошення результату.";

    public static function keyboard(): array
    {
        return ['reply_markup' => [
            'keyboard' => [['Мій баланс', 'Мій кабінет']], 'resize_keyboard' => true, 'is_persistent' => true,
        ]];
    }

    public static function balanceText(int $balance, int $available, bool $open): string
    {
        $tickets = $open
            ? "На квитки цього семестру доступно <b>{$available} ⭐</b>."
            : 'Обмін зірок на квитки зараз закритий.';
        $note = $balance < 0 ? "\n\nНаступні нарахування поступово покриють нестачу." : '';

        return "💫 <b>Мій баланс · {$balance} ⭐</b>\n\n🎟 $tickets$note";
    }

    private function welcome(int $chat, array $keyboard = []): void
    {
        $body = ['chat_id' => $chat, 'parse_mode' => 'HTML'] + $keyboard;
        $result = $this->send('sendPhoto', $body + ['caption' => self::WELCOME]);
        if ($result['status'] !== 'sent') {
            $this->send('sendMessage', $body + ['text' => self::WELCOME]);
        }
    }

    public function reply(int $chat, array $result): void
    {
        if (! config('stars.outbound')) {
            return;
        }
        [$class, $student, $mode] = $result;
        $body = ['chat_id' => $chat];
        if (! $student) {
            if ($mode === 'start') {
                $this->welcome($chat);
                $body['text'] = self::PIN;
            } else {
                $body['text'] = self::INVALID;
            }
        } else {
            $app = ['text' => 'Мій кабінет', 'web_app' => ['url' => rtrim(config('app.url'), '/').route('stars.app', [], false)]];
            if ($mode === 'menu' || $mode === 'start') {
                $this->send('setChatMenuButton', $body + ['menu_button' => ['type' => 'web_app'] + $app]);
                $keyboard = self::keyboard();
                if ($mode === 'start') {
                    $this->welcome($chat, $keyboard);
                } else {
                    $this->send('sendMessage', $body + $keyboard + [
                        'parse_mode' => 'HTML',
                        'text' => self::ACTIVATED,
                    ]);
                }
            }
            SemesterService::ensureCurrent();
            $body['text'] = \Illuminate\Support\Facades\DB::transaction(function () use ($class, $student) {
                if (SemesterService::drawing($class, $student->id)) {
                    return self::DRAWING;
                }
                $period = SemesterService::current($class);
                $sums = SemesterService::balance($class, $class->activeStudents()->find($student->id), $period);

                return self::balanceText($sums['balance'], $sums['available'], $period->open);
            });
            $body['reply_markup'] = ['inline_keyboard' => [[['text' => 'Відкрити кабінет'] + $app]]];
        }
        if (config('stars.lab') && ($student || $mode === 'start')) {
            $body['text'] .= "\n\n<i>".Release::LABEL.'</i>';
        }
        $this->send('sendMessage', $body + ['parse_mode' => 'HTML']);
    }

    public function deliver(array $body): array
    {
        $result = $this->send(isset($body['caption']) ? 'sendPhoto' : 'sendMessage', $body);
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
        abort_unless($token && in_array($method, ['sendMessage', 'sendPhoto', 'setChatMenuButton'], true), 503);
        try {
            $request = Http::connectTimeout(3)->timeout(8)->withoutRedirecting();
            if ($method === 'sendPhoto') {
                $path = resource_path('stars_bot_welcome.png');
                if (! is_file($path)) {
                    return ['status' => 'failed', 'error_code' => 'missing_welcome_photo'];
                }
                if (isset($body['reply_markup'])) {
                    $body['reply_markup'] = json_encode($body['reply_markup'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
                }
                $request->attach('photo', file_get_contents($path), basename($path), ['Content-Type' => 'image/png']);
            } else {
                $request->asJson();
            }
            $response = $request->post("https://api.telegram.org/bot{$token}/{$method}", $body);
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
