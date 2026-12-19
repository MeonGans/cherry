<?php

namespace App\Services\Stars\Scheduling;

use App\Models\Stars\SchoolClass;
use App\Services\Stars\SemesterService;
use App\Services\Stars\StarsClock;
use Carbon\CarbonImmutable;

final class Message
{
    public static function build(SchoolClass $class, object $student, object $box): ?array
    {
        $rows = $class->rows('notices')->where(['student_id' => $student->id, 'outbox_id' => $box->id])
            ->whereNull('suppressed_at')->where('visible_at', '<=', StarsClock::now())->orderBy('id')->get();
        $events = $learning = [];
        foreach ($rows as $row) {
            $data = json_decode($row->data_json, true, flags: JSON_THROW_ON_ERROR);
            if ($row->kind === 'remind') {
                $period = SemesterService::current($class);
                if (! $period->open || $period->window->event_id !== $data['event_id']) {
                    return null;
                }
                $price = $period->window->ticket_price;
                $count = intdiv(SemesterService::balance($class, $student, $period)['available'], $price);
                if (! $count) {
                    return null;
                }
                $end = CarbonImmutable::parse($period->window->closes_at, 'UTC')->setTimezone(StarsClock::kyiv())->format('d.m о H:i');
                $data = compact('end', 'price', 'count');
            } elseif ($row->kind === 'combo') {
                if ($data['day'] !== StarsClock::now()->setTimezone(StarsClock::kyiv())->toDateString()) {
                    continue;
                }
            } elseif ($row->kind === 'wheel_claim' || $row->kind === 'award') {
                $data['seen'] = (bool) $row->seen_at;
            } elseif (in_array($row->kind, ['manual', 'human', 'human_adjust', 'ticket_void', 'ticket_return', 'shop_return'], true)) {
                $tx = isset($data['transaction_id']) ? $class->rows('transactions')->where('student_id', $student->id)->find($data['transaction_id']) : null;
                $human = str_starts_with($row->kind, 'human');
                if ($tx && $human && (! $tx->origin_id || $box->kind === 'activation' || ($data['before_activation'] ?? $row->visible_at < $student->activated_at))) {
                    $detail = json_decode($tx->detail_json, true, flags: JSON_THROW_ON_ERROR);
                    $learning[$detail['year_start'].'/'.$detail['term_no']] = [$detail, $tx->id];

                    continue;
                }
                $data['target'] = $tx ? ['transaction_id' => $human ? $tx->id : ($tx->origin_id ?? $tx->id)] : ['tab' => 'tickets'];
            } else {
                continue;
            }
            $events[] = [$row->kind, $data];
        }
        foreach ($learning as [$detail, $id]) {
            if ($detail['total']) {
                $events[] = ['summary', ['detail' => $detail, 'target' => ['transaction_id' => $id]]];
            }
        }
        $message = self::render($events, $box->kind);
        if (! $message) {
            return null;
        }
        $url = rtrim(config('app.url'), '/').route('stars.app', [], false);
        if ($message['target']) {
            $url .= '?'.http_build_query($message['target']);
        }

        return ['chat_id' => $student->telegram_id, 'parse_mode' => 'HTML', 'text' => $message['text'],
            'reply_markup' => ['inline_keyboard' => [[['text' => $message['button'], 'web_app' => ['url' => $url]]]]]];
    }

    // Render resolved events only. The lab supplies examples without opening a class or creating notices.
    public static function render(array $events, string $kind = 'event'): ?array
    {
        $blocks = $target = [];
        $hint = null;
        $button = 'Відкрити кабінет';
        foreach ($events as [$type, $data]) {
            $delta = (int) ($data['delta'] ?? 0);
            if ($type === 'remind') {
                ['end' => $end, 'price' => $price, 'count' => $count] = $data;
                $blocks[] = "🎡 <b>Квитки на Колесо фортуни</b>\n\n"
                    ."Ще можна обміняти зірки на квитки. Обмін завершується <b>$end</b> за Києвом.\n\n"
                    ."🎟 Ціна квитка · <b>$price ⭐</b>\nДоступно квитків · <b>$count</b>";
                $button = 'Перейти до квитків';
                $target = ['tab' => 'tickets'];
            } elseif ($type === 'combo') {
                $blocks[] = "✨ <b>Світлячки · Комбо-тиждень ×2</b>\n"
                    ."Повтори 7 спалахів у правильному порядку й отримай <b>2 ⭐</b>. Винагороду можна здобути раз на тиждень.";
                $button = 'Зіграти у «Світлячки»';
                $target = ['tab' => 'games'];
            } elseif ($type === 'wheel_claim' || $type === 'award') {
                $reward = [];
                if (! ($data['seen'] ?? false)) {
                    $wheel = $type === 'wheel_claim';
                    $reward[] = $wheel ? '🎡 <b>Приз Колеса фортуни вручено!</b>' : '🏅 <b>У тебе нова нагорода!</b>';
                    $label = trim(preg_replace('/\s+/u', ' ', $data['label'] ?? ''));
                    if ($label !== '') {
                        $reward[] = '🎁 '.htmlspecialchars(mb_strimwidth($label, 0, 200, '…'), ENT_NOQUOTES | ENT_SUBSTITUTE, 'UTF-8');
                    }
                    $button = 'Переглянути нагороду';
                    if ($wheel && isset($data['spin_id'])) {
                        $target = ['spin_id' => $data['spin_id']];
                        $button = 'Переглянути виграш';
                    }
                }
                if ($delta) {
                    $reward[] = "🌟 <b>Нараховано +$delta ⭐</b>";
                }
                if ($reward) {
                    $blocks[] = implode("\n", $reward);
                }
            } elseif ($type === 'summary') {
                $blocks[] = self::summary($data['detail']);
                $target = $data['target'] ?? [];
                $button = 'Переглянути підсумок';
            } else {
                $target = $data['target'] ?? [];
                [$text, $button, $hint] = self::transaction($type, $delta);
                $blocks[] = $text;
            }
        }
        if (! $blocks) {
            return null;
        }
        if (count($blocks) > 1) {
            $target = [];
            $button = 'Відкрити кабінет';
            array_unshift($blocks, $kind === 'digest' ? '☀️ <b>Ранковий підсумок Stars</b>' : '💫 <b>Твої новини у Stars</b>');
        } elseif ($hint) {
            $blocks[] = $hint;
        }

        return ['text' => self::join($blocks), 'button' => $button, 'target' => $target];
    }

    private static function transaction(string $kind, int $delta): array
    {
        $change = ($delta < 0 ? '−' : '+').abs($delta).' ⭐';

        return match ($kind) {
            'manual' => $delta < 0
                ? ["📝 <b>Списання · $change</b>", 'Переглянути списання', 'Пояснення вчителя є в історії.']
                : ["🌟 <b>Зірки від учителя · $change</b>", 'Переглянути нарахування', 'За що саме? Зазирни в історію нарахувань.'],
            'human' => ["📚 <b>За навчання · $change</b>", 'Переглянути нарахування', 'У кабінеті можна побачити, скільки зірок приніс кожен предмет.'],
            'human_adjust' => ["📝 <b>Коригування за навчання · $change</b>", 'Переглянути зміни', 'В історії можна побачити, що змінилося.'],
            'ticket_void' => ["🎟 <b>Повернено за квиток · $change</b>", 'Переглянути квиток', 'Квиток на Колесо фортуни скасовано.'],
            'ticket_return' => ["🎡 <b>Повернено за квитки · $change</b>", 'Мої квитки', 'Розіграш завершився. Зірки за невикористані квитки знову на балансі.'],
            'shop_return' => ["🛍 <b>Повернено за покупку · $change</b>", 'Переглянути покупку', 'Зірки за покупку в магазині знову на балансі.'],
        };
    }

    private static function summary(array $detail): string
    {
        $text = '📚 <b>За навчання · семестр '.(int) $detail['term_no']."</b>\n\n";
        foreach (['base' => 'Тематичні оцінки', 'progress' => 'Особистий прогрес', 'streak' => 'Перша серія'] as $field => $label) {
            if ($detail[$field]) {
                $text .= "$label · ".(int) $detail[$field]." ⭐\n";
            }
        }

        return $text."\n<b>Разом за семестр · ".(int) $detail['total'].' ⭐</b>';
    }

    private static function join(array $blocks): string
    {
        // Keep HTML tags, entities and whole notices intact in long digests.
        $text = '';
        foreach ($blocks as $block) {
            $next = $text === '' ? $block : $text."\n\n".$block;
            if (mb_strlen($next) > 3900) {
                return $text."\n\nІнші події переглянь у кабінеті.";
            }
            $text = $next;
        }

        return $text;
    }
}
