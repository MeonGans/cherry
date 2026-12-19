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
        $lines = $learning = $target = [];
        $button = 'Переглянути події';
        foreach ($rows as $row) {
            $data = json_decode($row->data_json, true, flags: JSON_THROW_ON_ERROR);
            $delta = $data['delta'] ?? 0;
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
                $end = CarbonImmutable::parse($period->window->closes_at, 'UTC')->setTimezone(StarsClock::kyiv())->format('d.m H:i');
                $lines[] = "Обмін до $end за Києвом. Доступно квитків — $count по $price ⭐.";
                $button = 'Мої квитки';
                $target = ['tab' => 'tickets'];
            } elseif ($row->kind === 'combo') {
                if ($data['day'] === StarsClock::now()->setTimezone(StarsClock::kyiv())->toDateString()) {
                    $lines[] = 'Комбо-тиждень ×2 · Світлячки. За 7 спалахів цього тижня можна отримати 2 ⭐.';
                    $target = ['tab' => 'games'];
                }
            } elseif ($row->kind === 'wheel_claim' || $row->kind === 'award') {
                if (! $row->seen_at) {
                    $lines[] = $row->kind === 'wheel_claim' ? 'Вручено приз Колеса · '.$data['label'] : 'Нова нагорода';
                    if (isset($data['spin_id'])) {
                        $target = ['spin_id' => $data['spin_id']];
                        $button = 'Переглянути виграш';
                    }
                }
                if ($delta) {
                    $lines[] = "Нараховано $delta ⭐";
                }
            } elseif (in_array($row->kind, ['manual', 'human', 'human_adjust', 'ticket_void', 'ticket_return', 'shop_return'], true)) {
                $tx = isset($data['transaction_id']) ? $class->rows('transactions')->where('student_id', $student->id)->find($data['transaction_id']) : null;
                $target = $tx ? ['transaction_id' => str_starts_with($row->kind, 'human') ? $tx->id : ($tx->origin_id ?? $tx->id)] : ['tab' => 'tickets'];
                if ($tx && str_starts_with($row->kind, 'human') && (! $tx->origin_id || $box->kind === 'activation' || ($data['before_activation'] ?? $row->visible_at < $student->activated_at))) {
                    $detail = json_decode($tx->detail_json, true);
                    $learning[$detail['year_start'].'/'.$detail['term_no']] = $detail;
                    $button = 'Переглянути підсумок';

                    continue;
                }
                $label = match ($row->kind) {
                    'manual' => $delta < 0 ? 'Списано' : 'Нараховано',
                    'human' => 'Нараховано',
                    'human_adjust' => 'Коригування нарахування',
                    default => 'Повернено',
                };
                $amount = $row->kind === 'manual' ? abs($delta) : $delta;
                $lines[] = "$label · $amount ⭐";
            }
        }
        foreach ($learning as $detail) {
            if ($detail['total']) {
                $lines[] = "За навчання · семестр {$detail['term_no']} · {$detail['total']} ⭐";
                foreach (['base' => 'Тематичні оцінки', 'progress' => 'Особистий прогрес', 'streak' => 'Перша серія'] as $field => $label) {
                    if ($detail[$field]) {
                        $lines[] = "$label · {$detail[$field]} ⭐";
                    }
                }
            }
        }
        if (! $lines) {
            return null;
        }
        if (count($lines) > 1 && $box->kind === 'digest') {
            $target = [];
            $button = 'Переглянути події';
        }
        $url = rtrim(config('app.url'), '/').route('stars.app', [], false).($target ? '?'.http_build_query($target) : '');

        return ['chat_id' => $student->telegram_id, 'text' => mb_strimwidth(implode("\n", $lines), 0, 3900, '…'),
            'reply_markup' => ['inline_keyboard' => [[['text' => $button, 'web_app' => ['url' => $url]]]]]];
    }
}
