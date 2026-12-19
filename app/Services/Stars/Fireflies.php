<?php

namespace App\Services\Stars;

use App\Models\Stars\SchoolClass;
use Illuminate\Http\Request;

final class Fireflies
{
    public function __construct(private LedgerService $ledger)
    {
    }

    public static function info(SchoolClass $class, object $student, object $week): array
    {
        $id = $student->id;

        $start = StarsClock::parseLocal($week->week_start.'T00:00')->setTimezone(StarsClock::kyiv());

        return ['mode' => $week->game_mode, 'limit' => $week->game_mode === 'active' ? $week->multiplier : 0,
            'promotion' => $week->game_mode === 'active' && $week->multiplier > 1 ? [
                'name' => 'Комбо-тиждень', 'multiplier' => $week->multiplier,
                'start' => $start->toIso8601String(), 'end' => $start->addWeek()->toIso8601String(),
            ] : null,
            'earned' => $class->rows('firefly_rewards')->where(['student_id' => $id, 'week_id' => $week->id])->value('points') ?? 0,
            'record' => $class->rows('firefly_records')->where('student_id', $id)->value('best_length') ?? 0];
    }

    private static function sequence(int $level): array
    {
        $result = [];
        for ($i = 0; $i < $level + 2; $i++) {
            $result[] = random_int(1, 9);
        }

        return $result;
    }

    public function play(Request $request, ?int $game = null, bool $exit = false): array
    {
        $data = $game ? $request->validate(['level' => 'required|integer|min:1', 'version' => 'required|integer|min:1'] +
            ($exit ? [] : ['positions' => 'required|array|min:1', 'positions.*' => 'required|integer|between:1,9'])) : [];
        $operation = $game ? ($exit ? 'exit' : 'answer') : 'start';

        return Actions::run($request, 'firefly.'.$operation, [$game, $data], function ($class, $action, $digest, $owner) use ($game, $data, $exit) {
            $week = GameWeek::activate($class);
            abort_if($week->game_mode === 'paused', 409);
            $period = SemesterService::current($class, true);
            $student = $class->activeStudents()->lockForUpdate()->find($owner->id);
            $key = ['student_id' => $student->id, 'week_id' => $week->id];
            $row = $class->rows('firefly_games')->where($key)->where('status', 'playing')->lockForUpdate()->first();
            $now = StarsClock::now();
            abort_unless(! $now->lt($week->activated_at) && $week->week_start === $now->setTimezone(StarsClock::kyiv())->startOfWeek(1)->toDateString(), 409);
            if (! $game) {
                if ($row) {
                    return ['game' => $row->id, 'level' => $row->level_no, 'version' => $row->version, 'sequence' => json_decode($row->sequence_json, true)];
                }
                $sequence = self::sequence(1);
                $game = $class->rows('firefly_games')->insertGetId($class->fields() + $key + ['start_action_id' => $action, 'status' => 'playing',
                    'level_no' => 1, 'sequence_json' => json_encode($sequence), 'started_at' => $now]);

                return compact('game', 'sequence') + ['level' => 1, 'version' => 1];
            }
            abort_unless($row && $row->id === $game && $row->level_no === (int) $data['level'] && $row->version === (int) $data['version'], 409);
            $query = $class->rows('firefly_games')->where('id', $game);
            $end = ['ended_at' => $now, 'end_action_id' => $action, 'sequence_json' => null, 'updated_at' => $now];
            if ($exit) {
                $query->update($end + ['status' => 'abandoned']);

                return ['status' => 'abandoned'];
            }
            $expected = json_decode($row->sequence_json, true, flags: JSON_THROW_ON_ERROR);
            abort_unless(array_is_list($data['positions']) && count($data['positions']) <= count($expected), 422);
            foreach ($data['positions'] as $i => $position) {
                if ((int) $position !== $expected[$i]) {
                    $result = $this->complete($class, $row, $end);

                    return $result + ['mistake' => $i + 1, 'expected' => $expected[$i]];
                }
            }
            abort_unless(count($data['positions']) === count($expected), 422);
            $points = 0;
            if ($row->level_no === 5 && count($expected) === 7 && $week->game_mode === 'active' && ! $class->rows('firefly_rewards')->where($key)->exists()) {
                $points = $week->multiplier;
                $tx = $this->ledger->post($class, $action, $period, $student, 'firefly', $points,
                    ['version' => 1, 'week_id' => $week->id, 'game_id' => $game], 'Світлячки · 7 спалахів');
                $class->rows('firefly_rewards')->insert($key + ['class_id' => $class->class_id, 'game_id' => $game, 'transaction_id' => $tx,
                    'points' => $points, 'earned_at' => $now, 'created_at' => $now]);
            }
            $sequence = self::sequence($level = $row->level_no + 1);
            $version = $row->version + 1;
            $query->update(['level_no' => $level, 'best_length' => count($expected), 'sequence_json' => json_encode($sequence), 'version' => $version, 'updated_at' => $now]);

            return compact('game', 'level', 'sequence', 'version', 'points');
        });
    }

    private function complete(SchoolClass $class, object $row, array $end): array
    {
        $old = $class->rows('firefly_records')->where('student_id', $row->student_id)->lockForUpdate()->first();
        $score = $row->best_length;
        $improved = $old && $score > $old->best_length;
        $class->rows('firefly_games')->where('id', $row->id)->update($end + ['status' => 'completed', 'prior_record' => $old?->best_length, 'improved' => (int) $improved]);
        $record = max($score, $old->best_length ?? 0);
        $class->rows('firefly_records')->upsert([$class->fields() + ['student_id' => $row->student_id,
            'game_id' => ! $old || $improved ? $row->id : $old->game_id, 'games_completed' => ($old->games_completed ?? 0) + 1,
            'improvements' => ($old->improvements ?? 0) + (int) $improved, 'best_length' => $record,
            'achieved_at' => ! $old || $improved ? $end['ended_at'] : $old->achieved_at]], ['class_id', 'student_id'],
            ['game_id', 'games_completed', 'improvements', 'best_length', 'achieved_at', 'updated_at']);
        Progress::refresh($class, $row->student_id, 'games');

        return compact('score', 'record', 'improved') + ['status' => 'completed'];
    }
}
