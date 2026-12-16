<?php

namespace App\Http\Controllers;

use App\Models\PythonTestResult;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;

class PythonTestResultController extends Controller
{
    public function index(Request $request): Response
    {
        $filters = array_filter($request->validate([
            'school_class' => ['nullable', 'string', Rule::in(PythonTestResult::CLASSES)],
            'subgroup' => ['nullable', 'integer', Rule::in(PythonTestResult::SUBGROUPS)],
        ], [
            'school_class.*' => 'Виберіть клас зі списку.',
            'subgroup.*' => 'Виберіть підгрупу зі списку.',
        ]));

        $results = PythonTestResult::query()
            ->select(['id', 'student_name', 'school_class', 'subgroup', 'score', 'total', 'duration_seconds', 'created_at'])
            ->where($filters)
            ->latest()
            ->orderByDesc('id')
            ->paginate(25)
            ->appends($filters);

        return response()->view('admin.python-test.index', [
            'results' => $results,
            'filters' => $filters,
            'classes' => PythonTestResult::CLASSES,
            'subgroups' => PythonTestResult::SUBGROUPS,
        ])->header('Cache-Control', 'private, no-store');
    }

    public function show(int $result): Response
    {
        // Resolve the ID only after admin.auth, so guests cannot check whether a result exists.
        return response()->view('admin.python-test.show', [
            'result' => PythonTestResult::findOrFail($result),
        ])->header('Cache-Control', 'private, no-store');
    }
}
