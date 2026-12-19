<?php

namespace App\Http\Controllers\Stars\Admin;

use App\Services\Stars\Access\Roster;
use App\Services\Stars\ClassAccess;
use App\Services\Stars\HumanSnapshot;
use App\Services\Stars\HumanSyncService;
use App\Services\Stars\LedgerService;
use Illuminate\Http\Request;

final class StarsController
{
    public function index(Request $request)
    {
        $class = ClassAccess::teacher($request);
        if ($request->routeIs('stars.admin')) {
            \App\Services\Stars\SemesterService::ensureCurrent();
        }
        $students = $class->activeStudents()->orderBy('id')->get()->keyBy('id');
        $term = $class->term();
        $runs = $class->rows('human_runs')->where('term_id', $term->id)->latest('id');
        $revisions = $class->rows('human_revisions')->where('term_id', $term->id)->orderBy('student_id');
        $pending = (clone $revisions)->whereIn('status', ['pending', 'deferred']);
        if ($request->routeIs('stars.students')) {
            [$roster, $waiting] = HumanSnapshot::assignments($class, $term->id);

            return view('stars.admin.students', compact('class', 'students', 'roster', 'waiting', 'term'));
        }
        if ($request->routeIs('stars.learning')) {
            $recent = (clone $runs)->limit(20)->get(['id', 'received_at', 'status']);
            $run = $request->has('run') ? $runs->find($request->integer('run')) ?? abort(404) : $runs->first();
            $summary = $run ? json_decode($run->summary_json, true) : null;
            $courses = $class->rows('human_courses')->where('term_id', $term->id)->get();
            $preview = $run ? $revisions->where('run_id', $run->id)->get() : [];

            return view('stars.admin.learning', compact('class', 'students', 'term', 'courses', 'preview', 'run', 'recent', 'summary'));
        }
        if ($request->routeIs('stars.ledger')) {
            $student = $request->filled('student') ? $request->integer('student') : null;
            abort_if($student !== null && ! $students->has($student), 404);
            $ledger = $class->rows('transactions')->when($student, fn ($q) => $q->where('student_id', $student))
                ->latest('id')->paginate(50)->appends(['student' => $student])->fragment('history');
            $pending = $pending->get();

            $statuses = \App\Services\Stars\Scheduling\Outbox::ledgerStatuses($class, $ledger->getCollection());

            return view('stars.admin.ledger', compact('class', 'students', 'term', 'ledger', 'pending', 'student', 'statuses'));
        }

        $run = $runs->first();
        $pending = $pending->count();
        $wheel = $class->rows('wheel_events')->where('status', '<>', 'finished')->orderByRaw("CASE status WHEN 'live' THEN 0 WHEN 'planned' THEN 1 ELSE 2 END")
                ->orderByRaw('wheel_starts_at IS NULL')->orderBy('wheel_starts_at')->oldest('id')->first();
        if ($wheel) {
            $wheel->exchange = $class->rows('exchanges')->where('event_id', $wheel->id)->first();
            $wheel->sold = $class->rows('tickets')->where('event_id', $wheel->id)->where('status', '<>', 'voided')->count();
        }

        return view('stars.admin.index', compact('class', 'students', 'term', 'pending', 'run', 'wheel'));
    }

    private function done(Request $request, array $result, string $route)
    {
        return $request->expectsJson() ? response()->json($result) :
            redirect()->route('stars.'.$route)->with('success', 'Зміни збережено.');
    }

    public function token(Request $request)
    {
        $token = ClassAccess::rotate($request);
        if ($request->expectsJson()) {
            return response()->json(['token' => $token]);
        }

        return $token ? view('stars.admin.token', ['token' => $token, 'class' => ClassAccess::teacher($request)]) : redirect()->route('stars.settings')->with('success', 'Токен відкликано.');
    }

    public function import(Request $request, Roster $roster)
    {
        ClassAccess::teacher($request);

        return $this->done($request, $roster->import($request, HumanSnapshot::read($request)), 'students');
    }

    public function rebind(Request $request, int $student, Roster $roster)
    {
        return $this->done($request, $roster->rebind($request, $student), 'students');
    }

    public function changePending(Request $request, int $student, int $course, HumanSyncService $sync)
    {
        return $this->done($request, $sync->changePending($request, $student, $course), 'students');
    }

    public function file(Request $request, HumanSyncService $sync)
    {
        ClassAccess::teacher($request);

        return $this->done($request, $sync->sync($request), 'learning');
    }

    public function toggle(Request $request, int $course, HumanSyncService $sync)
    {
        return $this->done($request, $sync->toggle($request, $course), 'learning');
    }

    public function publish(Request $request, int $run, HumanSyncService $sync)
    {
        return $this->done($request, $sync->publish($request, $run), 'learning');
    }

    public function decision(Request $request, int $revision, HumanSyncService $sync)
    {
        return $this->done($request, $sync->decide($request, $revision), 'ledger');
    }

    public function grant(Request $request, LedgerService $ledger)
    {
        return $this->done($request, $ledger->grant($request), 'ledger');
    }
}
