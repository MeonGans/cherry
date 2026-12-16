<?php

namespace App\Http\Controllers;

use App\Models\PythonTestResult;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class PythonTestController extends Controller
{
    public function index(): Response
    {
        return response()->view('python-test.index', [
            'classes' => PythonTestResult::CLASSES,
            'subgroups' => PythonTestResult::SUBGROUPS,
            'total' => count(config('python-test')),
        ])->header('Cache-Control', 'private, no-store');
    }

    public function start(Request $request): RedirectResponse
    {
        $student = $request->validate([
            'student_name' => ['required', 'string', 'max:100', 'regex:/\p{L}/u'],
            'school_class' => ['required', 'string', Rule::in(PythonTestResult::CLASSES)],
            'subgroup' => ['required', 'integer', 'numeric', Rule::in(PythonTestResult::SUBGROUPS)],
        ], [
            'student_name.*' => 'Впиши своє ім’я (до 100 символів).',
            'school_class.*' => 'Вибери свій клас.',
            'subgroup.*' => 'Вибери свою підгрупу.',
        ]);

        $request->session()->put('python_test', [
            'id' => (string) Str::uuid(),
            'started_at' => now()->timestamp,
            'student' => $student,
            'order' => array_map(fn ($question) => Arr::shuffle(array_keys($question['options'])), config('python-test')),
        ]);

        return redirect()->route('python-test.questions');
    }

    public function questions(Request $request): Response|RedirectResponse
    {
        $attempt = $request->session()->get('python_test');
        if (! isset($attempt['order'])) {
            return redirect()->route(isset($attempt['result_id']) ? 'python-test.result' : 'python-test.index');
        }

        $questions = [];
        foreach (config('python-test') as $i => $question) {
            $questions[] = [
                'question' => $question['question'],
                'code' => $question['code'],
                'options' => array_map(fn ($index) => $question['options'][$index], $attempt['order'][$i]),
            ];
        }

        return response()->view('python-test.questions', [
            'attemptId' => $attempt['id'],
            'student' => $attempt['student'],
            'questions' => $questions,
        ])->header('Cache-Control', 'private, no-store');
    }

    public function submit(Request $request): RedirectResponse
    {
        $attempt = $request->session()->get('python_test');
        if (! $attempt || $request->input('attempt_id') !== $attempt['id']) {
            return redirect()->route('python-test.index')
                ->withErrors(['attempt' => 'Ця спроба вже неактивна. Розпочни тест знову.']);
        }
        if (isset($attempt['result_id'])) {
            return redirect()->route('python-test.result');
        }

        $questions = config('python-test');
        $data = $request->validate([
            'answers' => ['required', 'array:'.implode(',', array_keys($questions)), 'size:'.count($questions)],
            'answers.*' => ['required', 'regex:/^[0-3]$/D'],
        ], [
            'answers.*' => 'Вибери по одній відповіді на кожне запитання.',
        ]);

        $answers = [];
        $score = 0;
        foreach ($questions as $i => $question) {
            $selected = $attempt['order'][$i][$data['answers'][$i]];
            if ($selected === $question['correct']) {
                $score++;
            }
            // Keep the exact exercise and both answers for review even if the test changes.
            $answers[] = [
                'question' => $question['question'],
                'code' => $question['code'],
                'selected' => $question['options'][$selected],
                'correct' => $question['options'][$question['correct']],
            ];
        }

        $result = PythonTestResult::firstOrCreate(['attempt_id' => $attempt['id']], [
            ...$attempt['student'],
            'score' => $score,
            'total' => count($questions),
            'duration_seconds' => max(0, now()->timestamp - $attempt['started_at']),
            'answers' => $answers,
        ]);
        $request->session()->put('python_test', ['id' => $attempt['id'], 'result_id' => $result->id]);

        return redirect()->route('python-test.result');
    }

    public function result(Request $request): Response|RedirectResponse
    {
        $id = $request->session()->get('python_test.result_id');
        if (! $id) {
            return redirect()->route('python-test.index');
        }

        $result = PythonTestResult::select('attempt_id', 'score', 'total')->findOrFail($id);

        return response()->view('python-test.result', compact('result'))
            ->header('Cache-Control', 'private, no-store');
    }
}
