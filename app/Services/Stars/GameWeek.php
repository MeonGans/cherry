<?php

namespace App\Services\Stars;

use App\Models\Stars\SchoolClass;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class GameWeek
{
    public static function plan(Request $request): array
    {
        $data = $request->validate(['week_start' => 'required|date_format:Y-m-d', 'game_mode' => 'required|in:active,practice,paused',
            'multiplier' => 'required|integer|in:1,2', 'announce' => 'sometimes|boolean']);

        return Actions::run($request, 'games.plan', $data, function ($class, $action) use ($data) {
            $date = StarsClock::parseLocal($data['week_start'].'T00:00')->setTimezone(StarsClock::kyiv());
            abort_unless($date->isMonday() && $date->gt(StarsClock::now()), 422);
            $combo = $data['multiplier'] == 2;
            abort_if($combo && $data['game_mode'] !== 'active', 422);
            $row = $data + ['announce' => 0];
            $row['announce'] = (int) ($combo && $row['announce']);
            $class->rows('game_weeks')->upsert([$row + $class->fields() + ['action_id' => $action]], ['class_id', 'week_start'],
                ['game_mode', 'multiplier', 'announce', 'action_id', 'updated_at']);

            return $row;
        });
    }

    public static function ensure(): void
    {
        $date = StarsClock::now()->setTimezone(StarsClock::kyiv())->startOfWeek(1)->toDateString();
        if (! ClassAccess::current()->rows('game_weeks')->where('week_start', $date)->whereNotNull('activated_at')->exists()) {
            DB::transaction(fn () => self::activate(ClassAccess::current(true)), 3);
        }
    }

    public static function activate(SchoolClass $class): object
    {
        $now = StarsClock::now();
        $monday = $now->setTimezone(StarsClock::kyiv())->startOfWeek(1);
        $date = $monday->toDateString();
        $week = $class->rows('game_weeks')->where('week_start', $date)->lockForUpdate()->first();
        if ($week?->activated_at) {
            return $week;
        }
        $class->rows('firefly_games')->where('status', 'playing')->where('started_at', '<', $monday->utc())->update([
            'status' => 'expired', 'sequence_json' => null, 'ended_at' => $monday->utc(), 'updated_at' => $now]);
        if (! $week) {
            $class->rows('game_weeks')->insert($class->fields() + ['week_start' => $date, 'game_mode' => 'active', 'activated_at' => $now]);
        } else {
            $class->rows('game_weeks')->where('id', $week->id)->update(['activated_at' => $now, 'updated_at' => $now]);
        }
        Offers::weekly($class, $monday);

        return $class->rows('game_weeks')->where('week_start', $date)->first();
    }
}
