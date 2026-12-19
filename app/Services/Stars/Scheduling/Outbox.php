<?php

namespace App\Services\Stars\Scheduling;

use App\Jobs\StarsDelivery;
use App\Models\Stars\SchoolClass;
use App\Services\Stars\Actions;
use App\Services\Stars\SemesterService;
use App\Services\Stars\StarsClock;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

final class Outbox
{
    public static function quiet(CarbonImmutable $local): bool
    {
        return ($local->hour >= 22 || $local->hour < 10) && ! self::testDeliveryUntil();
    }

    public static function testDeliveryUntil(): ?CarbonImmutable
    {
        if (! config('stars.lab')) {
            return null;
        }
        // Expire by wall time, independent of a simulated or restored class clock.
        $until = (int) cache('stars.lab.delivery_until', 0);

        return $until > now()->timestamp ? CarbonImmutable::createFromTimestamp($until, StarsClock::kyiv()) : null;
    }

    public static function morning(CarbonImmutable $local): CarbonImmutable
    {
        return ($local->hour >= 22 ? $local->addDay() : $local)->setTime(10, 0);
    }

    public static function enabled(): bool
    {
        return config('stars.enabled') && config('stars.students') && config('stars.outbound');
    }

    public static function dispatch(int $id): void
    {
        if (self::enabled()) {
            StarsDelivery::dispatch($id)->onConnection('stars')->onQueue('stars')->afterCommit();
        }
    }

    public static function ledgerStatuses(SchoolClass $class, Collection $entries): array
    {
        $entries = $entries->whereIn('kind', ['manual', 'human', 'human_adjust']);
        if ($entries->isEmpty()) {
            return [];
        }
        $notices = $class->rows('notices')->whereIn('action_id', $entries->pluck('action_id')->unique())
            ->get(['notice_key', 'suppressed_at', 'outbox_id'])->keyBy('notice_key');
        $boxes = $class->rows('outbox')->whereIn('id', $notices->pluck('outbox_id')->filter()->unique())->get()->keyBy('id');
        $local = StarsClock::now()->setTimezone(StarsClock::kyiv());
        $statuses = [];
        foreach ($entries as $entry) {
            $notice = $notices->get($entry->business_key);
            $box = $boxes->get($notice?->outbox_id);
            $due = $box ? CarbonImmutable::parse($box->due_at, 'UTC')->setTimezone($local->timezone) : null;
            $statuses[$entry->id] = match (true) {
                ! $notice => 'Немає запису про сповіщення',
                (bool) $notice->suppressed_at => 'Пропущено через налаштування або стан отримувача',
                ! $box => 'Очікує активації бота',
                $box->status === 'sent' => 'Надіслано в Telegram',
                $box->status === 'sending' => 'Надсилається',
                $box->status === 'cancelled' => 'Скасовано',
                $box->status === 'unknown' => 'Немає підтвердження від Telegram',
                $box->status === 'failed' => 'Помилка Telegram · '.$box->error_code,
                ! self::enabled() || ! config('stars.token') => 'Надсилання вимкнено на сервері',
                self::quiet($local) => 'Тихі години · після 10:00 за Києвом',
                $local->lt($due) => 'Відкладено до '.$due->format('d.m H:i'),
                default => 'У черзі з '.$due->format('d.m H:i'),
            };
        }

        return $statuses;
    }

    // Called while holding the class lock, from a business action, binding or the scheduler.
    public static function collect(SchoolClass $class, ?int $action = null, ?int $activation = null): void
    {
        $now = StarsClock::now();
        $query = $class->rows('notices')->whereNull('outbox_id')->whereNull('suppressed_at')->where('visible_at', '<=', $now);
        if ($action) {
            $query->where('action_id', $action);
        }
        if ($activation) {
            $query->where('student_id', $activation);
        }
        $notices = $query->orderBy('id')->get()->groupBy('student_id');
        if ($notices->isEmpty()) {
            return;
        }
        $local = $now->setTimezone(StarsClock::kyiv());
        $students = $class->activeStudents()->whereIn('id', $notices->keys())->get()->keyBy('id');
        $send = [];
        foreach ($notices as $id => $rows) {
            $student = $students->get($id);
            foreach ($rows as $row) {
                $notice = $class->rows('notices')->where('id', $row->id);
                $remind = $row->kind === 'remind';
                if (! $student || $row->kind === 'ticket' || ! ($remind ? $student->notify_tickets : $student->notify_awards)) {
                    $notice->update(['suppressed_at' => $now, 'updated_at' => $now]);

                    continue;
                }
                if (! $student->telegram_id || ! $student->activated_at) {
                    continue;
                }
                $visible = $activation ? $local : CarbonImmutable::parse($row->visible_at, 'UTC')->setTimezone(StarsClock::kyiv());
                $due = $now;
                $expires = null;
                $day = null;
                if ($remind) {
                    $data = json_decode($row->data_json, true);
                    $key = 'remind/'.$data['event_id'];
                    $kind = 'remind';
                    $expires = $data['expires'];
                } elseif ($row->kind === 'combo' || self::quiet($visible) || self::quiet($local)) {
                    $morning = self::morning(self::quiet($local) ? $local : $visible);
                    $due = $morning->utc();
                    $day = $morning->toDateString();
                    $key = "digest/$day";
                    $kind = 'digest';
                } else {
                    $key = $activation ? 'activation/'.$student->auth_version : 'event/'.$row->action_id;
                    $kind = $activation ? 'activation' : 'event';
                }
                $identity = ['student_id' => $id, 'delivery_key' => hash('sha256', $key, true)];
                $box = $class->rows('outbox')->where($identity)->first();
                // A later opt-in may add new events to the same unsent night digest.
                if ($kind === 'digest' && $box?->status === 'cancelled' && $box->attempts === 0 && $due->gt($now)) {
                    $class->rows('outbox')->where('id', $box->id)->update(['status' => 'ready', 'updated_at' => $now]);
                    $box->status = 'ready';
                }
                if ($box && $box->status !== 'ready') {
                    $notice->update(['suppressed_at' => $now, 'updated_at' => $now]);

                    continue;
                }
                $delivery = $box?->id ?? $class->rows('outbox')->insertGetId($class->fields() + $identity + [
                    'kind' => $kind, 'status' => 'ready', 'due_at' => $due, 'expires_at' => $expires]);
                $notice->update(['digest_day' => $day, 'outbox_id' => $delivery, 'updated_at' => $now]);
                if ($action || $activation) {
                    if ($due->lte($now)) {
                        $send[$delivery] = true;
                    }
                }
            }
        }
        foreach (array_keys($send) as $delivery) {
            DB::afterCommit(fn () => self::dispatch($delivery));
        }
    }

    public static function preferences(SchoolClass $class, int $student, array $data): void
    {
        $now = StarsClock::now();
        foreach (['notify_awards' => false, 'notify_tickets' => true] as $key => $ticket) {
            if (! $data[$key]) {
                $pending = $class->rows('outbox')->where(['student_id' => $student, 'status' => 'ready'])->where('kind', $ticket ? '=' : '<>', 'remind');
                $ids = (clone $pending)->pluck('id');
                $pending->update(['status' => 'cancelled', 'updated_at' => $now]);
                $class->rows('notices')->where('student_id', $student)->whereNull('suppressed_at')
                    ->where(fn ($q) => $q->whereNull('outbox_id')->orWhereIn('outbox_id', $ids))
                    ->where('kind', $ticket ? '=' : '<>', 'remind')->update(['suppressed_at' => $now, 'updated_at' => $now]);
            }
        }
        $class->rows('students')->where('id', $student)->update($data + ['updated_at' => $now]);
    }

    public static function scheduled(SchoolClass $class, object $week, object $period): void
    {
        $now = StarsClock::now();
        $local = $now->setTimezone(StarsClock::kyiv());
        $linked = $class->activeStudents()->whereNotNull('telegram_id')->whereNotNull('activated_at');
        if ($week->announce && $week->multiplier === 2 && $week->game_mode === 'active' && $week->week_start === $local->toDateString()
            && $local->hour < 22 && ! $class->rows('actions')->where(['operation' => 'games.announce', 'request_key' => hash('sha256', $week->week_start, true)])->exists()) {
            $action = Actions::system($class, 'games.announce', $week->week_start);
            foreach ((clone $linked)->where('notify_awards', 1)->get() as $student) {
                self::add($class, $student->id, $action, 'combo', ['day' => $week->week_start]);
            }
        }
        $window = $period->window;
        if (! $window || $window->status !== 'scheduled' || $window->reminder_done_at || $window->remind_at > $now->format('Y-m-d H:i:s.u')) {
            return;
        }
        $reminder = CarbonImmutable::parse($window->remind_at, 'UTC')->setTimezone(StarsClock::kyiv());
        $cutoff = $reminder->setTime(22, 0);
        if ($reminder->gte($cutoff) && self::testDeliveryUntil()) {
            $cutoff = $reminder->addMinutes(15);
        }
        $end = $cutoff->utc()->min(CarbonImmutable::parse($window->closes_at, 'UTC'));
        if ($period->open && $window->opens_at <= $window->remind_at && $now->lt($end) && ! self::quiet($local)) {
            $action = Actions::system($class, 'exchange.remind', (string) $window->event_id);
            foreach ($linked->where('notify_tickets', 1)->get() as $student) {
                if (SemesterService::balance($class, $student, $period)['available'] >= $window->ticket_price) {
                    self::add($class, $student->id, $action, 'remind', ['event_id' => $window->event_id, 'expires' => $end->format('Y-m-d H:i:s.u')]);
                }
            }
        }
        $class->rows('exchanges')->where('id', $window->id)->update(['reminder_done_at' => $now, 'updated_at' => $now]);
    }

    private static function add(SchoolClass $class, int $id, int $action, string $kind, array $data): void
    {
        $class->rows('notices')->insert($class->fields() + ['student_id' => $id, 'action_id' => $action, 'kind' => $kind,
            'notice_key' => hash('sha256', "$kind/$action/$id", true), 'visible_at' => StarsClock::now(), 'data_json' => json_encode($data, JSON_THROW_ON_ERROR)]);
    }
}
