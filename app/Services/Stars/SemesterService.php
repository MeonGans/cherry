<?php

namespace App\Services\Stars;

use App\Models\Stars\SchoolClass;
use Illuminate\Support\Facades\DB;

final class SemesterService
{
    public static function ensureCurrent(): void
    {
        if (! ClassAccess::current()->rows('exchanges')->where('status', 'scheduled')
            ->where('closes_at', '<=', StarsClock::now()->format('Y-m-d H:i:s.u'))->exists()) {
            return;
        }
        DB::transaction(fn () => self::current(ClassAccess::current(true), true), 3);
    }

    public static function current(SchoolClass $class, bool $write = false): object
    {
        $query = $class->rows('semesters')->where('starts_at', '<=', StarsClock::now())->latest('starts_at');
        $period = ($write ? $query->lockForUpdate() : $query)->first();
        abort_unless($period, 409);
        $events = $class->rows('wheel_events')->where('semester_id', $period->id);
        $event = ($write ? $events->lockForUpdate() : $events)->first();
        $windows = $class->rows('exchanges')->where('event_id', $event?->id);
        $window = $event ? ($write ? $windows->lockForUpdate() : $windows)->first() : null;
        $now = StarsClock::now()->format('Y-m-d H:i:s.u');
        $scheduled = $window?->status === 'scheduled';
        if ($write && $scheduled && $now >= $window->closes_at) {
            $tickets = $class->rows('tickets')->where('event_id', $event->id)->where('status', 'issued')
                ->orderBy('id')->lockForUpdate()->pluck('id')->all();
            for ($i = count($tickets) - 1; $i > 0; $i--) {
                $j = random_int(0, $i);
                [$tickets[$i], $tickets[$j]] = [$tickets[$j], $tickets[$i]];
            }
            foreach ($tickets as $index => $id) {
                $class->rows('tickets')->where('id', $id)->update(['draw_order' => $index + 1, 'updated_at' => $now]);
            }
            $next = $class->rows('semesters')->insertGetId($class->fields() + [
                'name' => 'Семестр від '.\Carbon\CarbonImmutable::parse($window->closes_at, 'UTC')->setTimezone(StarsClock::kyiv())->toDateString(),
                'starts_at' => $window->closes_at,
            ]);
            $class->rows('exchanges')->where('id', $window->id)->update([
                'status' => 'closed', 'next_semester_id' => $next, 'closed_at' => $now, 'updated_at' => $now,
            ]);

            return self::current($class, true);
        }
        $period->open = $scheduled && $window->opens_at <= $now && $now < $window->closes_at;
        $period->window = $window;

        return $period;
    }

    public static function drawing(SchoolClass $class, int $student): bool
    {
        return $class->rows('spins')->where('student_id', $student)->whereNull('shown_at')->exists();
    }

    public static function balance(SchoolClass $class, object $student, ?object $period = null): array
    {
        $period ??= self::current($class);
        $limit = $class->rows('transactions')->where('student_id', $student->id)
            ->where('limit_semester_id', $period->id)->sum('limit_delta');

        return ['balance' => $student->balance, 'available' => $period->open ? max(0, min($student->balance, $limit)) : 0];
    }
}
