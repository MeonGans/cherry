<?php

namespace App\Http\Controllers\Stars\Admin;

use App\Services\Stars\Access\Roster;
use App\Services\Stars\Actions;
use App\Services\Stars\ClassAccess;
use App\Services\Stars\Lab\Scenarios;
use App\Services\Stars\Lab\Snapshots;
use App\Services\Stars\SemesterService;
use App\Services\Stars\StarsClock;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class LabController
{
    public function index(Request $request, Snapshots $snapshots)
    {
        abort_unless(config('stars.lab'), 404);
        $class = ClassAccess::teacher($request);
        $student = $class->activeStudents()->orderBy('id')->first();
        $now = StarsClock::now()->setTimezone(StarsClock::kyiv());
        $period = SemesterService::current($class);
        $notices = DB::table('stars_notices as n')->where('n.class_id', $class->class_id)->leftJoin('stars_outbox as o', 'o.id', '=', 'n.outbox_id')
            ->latest('n.id')->limit(40)->get(['n.student_id', 'n.kind', 'n.visible_at', 'n.suppressed_at', 'o.status', 'o.error_code']);
        $game = $student ? $class->rows('firefly_games')->where('student_id', $student->id)->where('status', 'playing')->latest('id')->first() : null;

        $saves = $snapshots->listing($class);

        return view('stars.admin.lab', compact('class', 'student', 'now', 'period', 'notices', 'game', 'saves'));
    }

    public function snapshot(Request $request, Snapshots $snapshots)
    {
        abort_unless(config('stars.lab'), 404);
        ClassAccess::teacher($request);
        $data = $request->validate([
            'operation' => 'required|in:save,restore,delete',
            'name' => 'required_if:operation,save|string|max:100',
            'snapshot_id' => 'required_unless:operation,save|integer|min:1',
            'confirmed' => 'accepted_if:operation,restore,delete',
        ]);
        try {
            $snapshots->apply($request, $data);
        } catch (\DomainException $e) {
            return $request->expectsJson() ? response()->json(['message' => $e->getMessage()], 409)
                : to_route('stars.lab')->withErrors([$e->getMessage()]);
        }

        return to_route('stars.lab')->with('success', match ($data['operation']) {
            'save' => 'Стан тестового класу збережено.',
            'restore' => 'Стан класу відновлено. Онови вкладки колеса, проєктор і мініапку. Попередній стан доступний в автозбереженні.',
            'delete' => 'Збереження видалено. Поточний стан класу не змінився.',
        });
    }

    public function run(Request $request, Roster $roster, Scenarios $scenarios)
    {
        abort_unless(config('stars.lab'), 404);
        $class = ClassAccess::teacher($request);
        $data = $request->validate([
            'scenario' => 'required|string|max:20', 'balance' => 'required_if:scenario,balance|integer|between:-10000,100000',
            'mode' => 'required_if:scenario,game|in:active,combo,practice,paused',
            'level' => 'required_if:scenario,game|integer|between:1,50',
            'sequence' => 'nullable|string|regex:/^[1-9]{3,52}$/D',
            'record' => 'nullable|integer|between:0,100|not_in:1,2', 'reset_reward' => 'sometimes|boolean',
            'local' => 'required_if:scenario,time|date_format:Y-m-d\TH:i',
        ]);
        $op = $data['scenario'];
        if ($op === 'seed') {
            $code = Str::random(18);
            $students = [];
            foreach (range(1, 30) as $n) {
                $name = $n === 1 ? 'Стів' : "Учень $n";
                $students[] = ['full_name' => "TEST · $name", 'display_name' => $name, 'public_alias' => "Зірка $n",
                    'activation_code' => $n === 1 ? $code : Str::random(32), 'courses' => ['ALG' => 'A']];
            }
            DB::transaction(function () use ($request, $class, $roster, $students) {
                $roster->import($request, ['courses' => [['course_code' => 'ALG', 'title' => 'Алгебра',
                    'subject_key' => 'algebra', 'is_enabled' => true]], 'students' => $students]);
                $class->rows('human_terms')->update(['published_at' => StarsClock::now()]);
                $class->forceFill(['name' => 'TEST · 7-Г'])->save();
            });

            return to_route('stars.lab')->with('activation', $code);
        }
        if ($op === 'time') {
            $at = StarsClock::parseLocal($data['local']);
            abort_if($at->lt('2026-08-31 21:00:00') || $at->gt(now('UTC')->addYears(2)), 422);
            Cache::forever('stars.lab.offset', $at->timestamp - now('UTC')->timestamp);
        } elseif ($op === 'real') {
            Cache::forget('stars.lab.offset');
        } else {
            Actions::run($request, 'lab.scenario', $data, fn ($class, $action) => $scenarios->apply($class, $action, $data));
        }

        return to_route('stars.lab')->with('success', 'Тестовий стан оновлено. Онови кабінет у Telegram.');
    }
}
