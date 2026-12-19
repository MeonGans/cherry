<?php

namespace App\Services\Stars\Lab;

use App\Services\Stars\Scheduling\Message;
use App\Services\Stars\Scheduling\Outbox;
use App\Services\Stars\TelegramClient;

final class NotificationSamples
{
    public static function enabled(): bool
    {
        return config('stars.lab') === true && Outbox::enabled() && config('stars.token')
            && Environment::allows(config('stars.lab_chat'));
    }

    // Fixed examples only. No student, transaction, spin or recipient is taken from a request.
    public static function groups(): array
    {
        abort_unless(config('stars.lab'), 404);
        $balance = fn (string $text) => self::button($text, 'Відкрити кабінет');
        $gift = ['award', ['label' => 'Перша перемога']];
        $credit = ['manual', ['delta' => 10]];
        $combo = ['combo', []];

        return [
            'Перший вхід' => [
                'welcome' => ['Вітання з фото', ['caption' => TelegramClient::WELCOME]],
                'pin' => ['Запит PIN-коду', ['text' => TelegramClient::PIN]],
                'invalid' => ['Неправильний код', ['text' => TelegramClient::INVALID]],
                'activated' => ['Успішна активація', ['text' => TelegramClient::ACTIVATED] + TelegramClient::keyboard()],
            ],
            'Баланс' => [
                'closed' => ['Обмін закритий', $balance(TelegramClient::balanceText(0, 0, false))],
                'open' => ['Обмін відкритий', $balance(TelegramClient::balanceText(75, 75, true))],
                'negative' => ['Від’ємний баланс', $balance(TelegramClient::balanceText(-5, 0, true))],
                'drawing' => ['Під час розіграшу', $balance(TelegramClient::DRAWING)],
            ],
            'Зірки та навчання' => [
                'credit' => ['Зірки від учителя', self::events([$credit])],
                'debit' => ['Списання', self::events([['manual', ['delta' => -5]]])],
                'summary' => ['Підсумок за семестр', self::events([['summary', ['detail' => [
                    'term_no' => 1, 'base' => 58, 'progress' => 12, 'streak' => 5, 'total' => 75,
                ]]]])],
                'learning' => ['Нові нарахування', self::events([['human', ['delta' => 8]]])],
                'decrease' => ['Коригування в мінус', self::events([['human_adjust', ['delta' => -3]]])],
                'increase' => ['Коригування в плюс', self::events([['human_adjust', ['delta' => 4]]])],
            ],
            'Квитки та призи' => [
                'remind' => ['Нагадування про обмін', self::events([['remind', ['end' => '21.12 о 16:00', 'price' => 30, 'count' => 2]]])],
                'void' => ['Скасований квиток', self::events([['ticket_void', ['delta' => 30]]])],
                'prize' => ['Вручення призу', self::events([['wheel_claim', ['label' => 'Панда у навушниках', 'spin_id' => 1]]])],
                'refund' => ['Після розіграшу', self::events([['ticket_return', ['delta' => 60]]])],
            ],
            'Гра, нагороди й магазин' => [
                'award' => ['Нова нагорода', self::events([$gift])],
                'shop' => ['Повернення покупки', self::events([['shop_return', ['delta' => 15]]])],
                'combo' => ['Комбо-тиждень', self::events([$combo])],
                'digest' => ['Ранковий підсумок', self::events([$combo, $credit, $gift], 'digest')],
            ],
        ];
    }

    private static function events(array $events, string $kind = 'event'): array
    {
        $message = Message::render($events, $kind);

        return self::button($message['text'], $message['button']);
    }

    private static function button(string $text, string $label): array
    {
        // Opening the regular Mini App can advance the game week and mark notices as seen.
        return ['text' => $text, 'reply_markup' => ['inline_keyboard' => [[[
            'text' => $label, 'web_app' => ['url' => route('stars.sample.info')],
        ]]]]];
    }
}
