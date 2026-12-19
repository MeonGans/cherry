<?php

namespace App\Http\Controllers\Stars\Bot;

use App\Services\Stars\Access\Activation;
use App\Services\Stars\TelegramClient;
use Illuminate\Http\Request;

final class WebhookController
{
    public function __invoke(Request $request, string $botKey, Activation $activation, TelegramClient $telegram)
    {
        $secret = config('stars.webhook');
        abort_unless($secret && hash_equals($secret, $request->header('X-Telegram-Bot-Api-Secret-Token', '')), 401);
        abort_unless($botKey === config('stars.bot'), 404);
        $payload = json_decode($request->getContent(), true, 16);
        $update = $payload['update_id'] ?? null;
        $message = $payload['message'] ?? [];
        $sender = $message['from']['id'] ?? null;
        $text = $message['text'] ?? null;
        abort_unless(is_int($update) && $update >= 0 && is_int($sender) && $sender > 0 && is_string($text)
            && ($message['chat']['type'] ?? null) === 'private' && ($message['chat']['id'] ?? null) === $sender
            && ! ($message['from']['is_bot'] ?? false), 422);
        if (! \App\Services\Stars\Lab\Environment::allows($sender)) {
            return response()->json(['ok' => true]);
        }
        $result = $activation->process($update, $sender, $text);
        if ($result) {
            $telegram->reply($sender, $result);
        }

        return response()->json(['ok' => true]);
    }
}
