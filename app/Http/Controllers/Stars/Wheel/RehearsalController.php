<?php

namespace App\Http\Controllers\Stars\Wheel;

use App\Services\FortuneReel;
use App\Services\Stars\ClassAccess;
use App\Services\Stars\WheelAdapter;
use App\Services\Stars\WheelRehearsal;
use Illuminate\Http\Request;

final class RehearsalController
{
    public function __construct(private WheelRehearsal $rehearsal) {}

    public function index(Request $request, int $event)
    {
        $class = ClassAccess::teacher($request);
        $row = $class->rows('wheel_events')->find($event) ?? abort(404);
        $students = $class->activeStudents()->orderBy('full_name')->pluck('full_name', 'id');
        $run = $this->rehearsal->current($class);

        return view('stars.admin.rehearsal', compact('class', 'row', 'students', 'run'));
    }

    public function update(Request $request, int $event, string $step)
    {
        $class = ClassAccess::teacher($request);
        abort_unless($class->rows('wheel_events')->where('id', $event)->exists(), 404);
        $data = $request->validate($step === 'start' ? ['student_id' => 'required|integer|min:1'] : ['run' => 'required|uuid']);
        $this->rehearsal->update($class, $event, $step, $data);

        return to_route('stars.rehearsal', $event);
    }

    public function state(Request $request, int $event): array
    {
        $class = ClassAccess::teacher($request);
        $run = $this->rehearsal->current($class);
        if ($run && ($run['event'] !== $event || ! $class->activeStudents()->where('id', $run['student'])->exists())) {
            $run = null;
        }

        $result = ($run['phase'] ?? null) === 'spin' ? $run['result'] : null;
        if ($result) {
            $result['sectors'] = WheelAdapter::projectorSectors($result['sectors']);
        }

        return [
            'rehearsal' => true, 'current' => $run['ticket'] ?? null, 'next' => null,
            'finished' => ! $run, 'result' => $result,
        ];
    }

    public function screen(Request $request, int $event, FortuneReel $reel)
    {
        return ProjectorController::render($this->state($request, $event), route('stars.rehearsal.state', $event), $reel);
    }
}
