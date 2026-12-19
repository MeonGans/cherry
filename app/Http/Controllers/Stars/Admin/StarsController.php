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
        $students = $class->activeStudents()->orderBy('id')->get()->keyBy('id');
        $term = $class->term();
        $runs = $class->rows('human_runs')->where('term_id', $term->id)->latest('id');
        $recent = (clone $runs)->limit(20)->get(['id', 'received_at', 'status']);
        $run = $request->has('run') ? $runs->find($request->integer('run')) : $runs->first();
        abort_if($request->has('run') && ! $run, 404);
        $summary = $run ? json_decode($run->summary_json, true) : null;
        $courses = $class->rows('human_courses')->where('term_id', $term->id)->get();
        $revisions = $class->rows('human_revisions')->where('term_id', $term->id)->orderBy('student_id');
        $pending = (clone $revisions)->whereIn('status', ['pending', 'deferred'])->get();
        $preview = $run ? $revisions->where('run_id', $run->id)->get() : [];
        $ledger = $class->rows('transactions')->latest('id')->paginate(50);
        $roster = HumanSnapshot::roster($class, $term->id);
        $wheel = null;
        if ($request->routeIs('stars.admin')) {
            \App\Services\Stars\SemesterService::ensureCurrent();
            $wheel = $class->rows('wheel_events')->where('status', '<>', 'finished')->oldest('id')->first();
            if ($wheel) {
                $wheel->exchange = $class->rows('exchanges')->where('event_id', $wheel->id)->first();
                $wheel->sold = $class->rows('tickets')->where('event_id', $wheel->id)->where('status', '<>', 'voided')->count();
            }
        }

        return view('stars.admin.index', compact('class', 'students', 'term', 'courses', 'pending', 'preview', 'run', 'recent', 'summary', 'ledger', 'roster', 'wheel'));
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

        return $token ? view('stars.admin.token', compact('token')) : redirect()->route('stars.learning')->with('success', 'Токен відкликано.');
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
