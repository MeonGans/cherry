<?php

namespace App\Services\Stars\Scheduling;

use App\Services\Stars\ClassAccess;
use App\Services\Stars\GameWeek;
use App\Services\Stars\SemesterService;
use App\Services\Stars\StarsClock;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

final class StarsTick
{
    public function run(): void
    {
        if (! config('stars.enabled')) {
            return;
        }
        DB::transaction(function () {
            $class = ClassAccess::current(true);
            $week = GameWeek::activate($class);
            $period = SemesterService::current($class, true);
            Outbox::scheduled($class, $week, $period);
            Outbox::collect($class);
            $now = StarsClock::now();
            $class->rows('outbox')->where('status', 'sending')->where('lease_until', '<=', $now)->update([
                'status' => 'unknown', 'lease_until' => null, 'error_code' => 'lease_expired', 'updated_at' => $now]);
            $class->rows('outbox')->where('status', 'ready')->where('expires_at', '<=', $now)->update(['status' => 'cancelled', 'updated_at' => $now]);
            if (Outbox::enabled() && ! Outbox::quiet($now->setTimezone(StarsClock::kyiv()))) {
                $ids = $class->rows('outbox')->where('status', 'ready')->where('due_at', '<=', $now)->orderBy('due_at')->orderBy('id')->limit(50)->pluck('id');
                foreach ($ids as $id) {
                    DB::afterCommit(fn () => Outbox::dispatch($id));
                }
            }
            DB::afterCommit(fn () => Cache::forever('stars.tick', StarsClock::now()->toIso8601String()));
        }, 3);
    }
}
