<?php

namespace App\Services\Stars;

use App\Models\Stars\SchoolClass;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;

final class ExchangeService
{
    public static function reminder(CarbonImmutable $close): CarbonImmutable
    {
        $local = $close->utc()->subMinutes(180)->setTimezone(StarsClock::kyiv());
        if ($local->hour >= 10 && $local->hour < 22) {
            return $local->utc();
        }
        $evening = config('stars.reminder_evening_time');
        abort_unless(preg_match('/^(1\d|2[01]):[0-5]\d$/D', $evening), 422);

        return ($local->hour < 10 ? $local->subDay() : $local)->setTimeFromTimeString($evening)->utc();
    }

    public function create(Request $request): array
    {
        $data = $request->validate(['semester_id' => 'required|integer|min:1', 'name' => 'required|string|max:120']);

        return Actions::run($request, 'wheel.create', $data, function ($class) use ($data) {
            $period = SemesterService::current($class, true);
            abort_unless($period->id === (int) $data['semester_id'] && ! $class->rows('wheel_events')->where('semester_id', $period->id)->exists(), 409);
            $id = $class->rows('wheel_events')->insertGetId($class->fields() + $data + ['status' => 'draft']);

            return ['event_id' => $id];
        });
    }

    public function save(Request $request, int $event): array
    {
        $data = $request->validate([
            'version' => 'required|integer|min:0', 'ticket_price' => 'required|integer|min:1|max:2147483647',
            'opens_at' => 'required|date_format:Y-m-d\TH:i', 'closes_at' => 'required|date_format:Y-m-d\TH:i',
            'wheel_starts_at' => 'nullable|date_format:Y-m-d\TH:i', 'status' => 'required|in:draft,scheduled',
            'name' => 'required|string|max:120',
        ]);
        $data['event_id'] = $event;

        return Actions::run($request, 'wheel.exchange', $data, function (SchoolClass $class) use ($event, $data) {
            $period = SemesterService::current($class, true);
            $row = $class->rows('wheel_events')->lockForUpdate()->find($event) ?? abort(404);
            $window = $class->rows('exchanges')->where('event_id', $event)->lockForUpdate()->first();
            $now = StarsClock::now();
            abort_unless($row->semester_id === $period->id && ($window->version ?? 0) === (int) $data['version']
                && (! $window || $window->status === 'draft' || ($window->status === 'scheduled' && $now->format('Y-m-d H:i:s.u') < $window->opens_at)), 409);
            $parse = fn ($date) => CarbonImmutable::parse($date, StarsClock::kyiv())->utc();
            $open = $parse($data['opens_at']);
            $close = $parse($data['closes_at']);
            $start = empty($data['wheel_starts_at']) ? null : $parse($data['wheel_starts_at']);
            abort_unless($open->gte(CarbonImmutable::parse($period->starts_at, 'UTC')) && $open->lt($close)
                && $close->gt($now) && (! $start || $start->gte($close)), 422);
            $remind = self::reminder($close);
            $fields = ['opens_at' => $open, 'closes_at' => $close, 'remind_at' => $remind,
                'status' => $data['status'], 'ticket_price' => $data['ticket_price'], 'version' => $data['version'] + 1, 'updated_at' => $now];
            if ($window) {
                $class->rows('exchanges')->where('id', $window->id)->update($fields);
            } else {
                $class->rows('exchanges')->insert($fields + $class->fields() + ['event_id' => $event]);
            }
            $class->rows('wheel_events')->where('id', $event)->update([
                'name' => $data['name'], 'wheel_starts_at' => $start, 'updated_at' => $now,
                'status' => $data['status'] === 'scheduled' ? 'planned' : 'draft',
            ]);
            if (! $class->rows('collections')->where('code', "wheel/$event")->exists()) {
                $series = $class->rows('collections')->insertGetId($class->fields() + [
                    'kind' => 'wheel', 'code' => "wheel/$event", 'name' => $data['name'],
                ]);
                foreach (['avatar' => 'Аватар', 'frame' => 'Рамка', 'background' => 'Фон'] as $slot => $name) {
                    $class->rows('items')->insert($class->fields() + [
                        'collection_id' => $series, 'channel' => 'wheel', 'slot' => $slot, 'sku' => "wheel/$event/$slot",
                        'name' => $name.' · '.($close->setTimezone(StarsClock::kyiv())->month === 12 ? 'Новорічна серія' : mb_substr($data['name'], 0, 100)),
                    ]);
                }
            }

            return ['event_id' => $event, 'version' => $fields['version'], 'remind_at' => $remind->toIso8601String(),
                'warning' => $remind->lt($open) ? 'Нагадування раніше відкриття. Його буде пропущено.' : null];
        });
    }
}
