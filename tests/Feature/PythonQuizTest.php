<?php

namespace Tests\Feature;

use App\Models\PythonTestResult;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PythonQuizTest extends TestCase
{
    use RefreshDatabase;

    private const STUDENT = ['student_name' => 'Марія Коваль', 'school_class' => '9-Д', 'subgroup' => '2'];

    protected function setUp(): void
    {
        if (! in_array('sqlite', \PDO::getAvailableDrivers(), true)) {
            $this->markTestSkipped('The pdo_sqlite extension is required for database feature tests.');
        }

        $_ENV['DB_CONNECTION'] = $_SERVER['DB_CONNECTION'] = 'sqlite';
        $_ENV['DB_DATABASE'] = $_SERVER['DB_DATABASE'] = ':memory:';

        parent::setUp();
    }

    public function test_public_form_requires_a_name_and_valid_class_and_subgroup(): void
    {
        $this->get(route('python-test.index'))
            ->assertOk()
            ->assertViewHas('classes', ['9-А', '9-Б', '9-В', '9-Д', '9-Е'])
            ->assertViewHas('subgroups', [1, 2])
            ->assertViewHas('total', 24);

        $this->post(route('python-test.start'), [
            'student_name' => '   ', 'school_class' => '9-Г', 'subgroup' => '3',
        ])->assertSessionHasErrors(array_keys(self::STUDENT))
            ->assertSessionMissing('python_test');

        $this->get(route('python-test.questions'))->assertRedirectToRoute('python-test.index');
        $this->get(route('python-test.result'))->assertRedirectToRoute('python-test.index');
    }

    public function test_server_grades_the_displayed_options_and_saves_one_result_per_attempt(): void
    {
        $id = $this->start();
        $questions = $this->get(route('python-test.questions'))
            ->assertOk()
            ->assertViewHas('attemptId', $id)
            ->viewData('questions');
        $this->assertCount(24, $questions);
        $this->get(route('python-test.questions'))->assertViewHas('questions', $questions);

        $answers = [];
        foreach ($questions as $i => $question) {
            $this->assertArrayNotHasKey('correct', $question);
            $this->assertCount(4, array_unique($question['options']));
            $key = config('python-test.'.$i);
            $option = array_search($key['options'][$key['correct']], $question['options'], true);
            $this->assertNotFalse($option);
            $answers[$i] = (string) $option;
        }

        // Deliberately choose one wrong answer and send a forged score and name.
        $wrong = array_search('15', $questions[23]['options'], true);
        $this->assertNotFalse($wrong);
        $answers[23] = (string) $wrong;
        $payload = ['attempt_id' => $id, 'answers' => $answers, 'score' => 24, 'student_name' => 'Інше ім’я'];
        $this->post(route('python-test.submit'), $payload)->assertRedirectToRoute('python-test.result');
        $this->post(route('python-test.submit'), $payload)->assertRedirectToRoute('python-test.result');

        $result = PythonTestResult::sole();
        $this->assertDatabaseHas('python_test_results', [
            ...self::STUDENT, 'attempt_id' => $id, 'score' => 23, 'total' => 24,
        ]);
        $this->assertSame(11.5, $result->grade);
        $this->assertCount(24, $result->answers);
        $this->assertSame('str', $result->answers[22]['selected']);
        $this->assertSame('15', $result->answers[23]['selected']);
        $this->assertSame('123', $result->answers[23]['correct']);
        $this->get(route('python-test.result'))->assertOk()->assertSeeText('11,5');

        $this->flushSession();
        $this->get(route('python-test.result', ['id' => $result->id]))->assertRedirectToRoute('python-test.index');
        $this->post(route('python-test.submit'), $payload)->assertSessionHasErrors('attempt');
    }

    public function test_only_the_admin_sees_the_duration_measured_by_the_server(): void
    {
        $this->freezeTime();
        $id = $this->start();
        $this->travel(6)->minutes();
        $this->get(route('python-test.questions'))->assertOk()->assertDontSee('started_at');
        $this->travel(8)->seconds();
        $payload = ['attempt_id' => $id, 'answers' => array_fill(0, 24, '0'), 'duration_seconds' => 1];
        $this->post(route('python-test.submit'), $payload)->assertRedirectToRoute('python-test.result');
        $this->travel(1)->minute();
        $this->post(route('python-test.submit'), $payload);

        $result = PythonTestResult::sole();
        $this->assertSame(368, $result->duration_seconds);
        $this->get(route('python-test.result'))->assertOk()->assertDontSee('6 хв 08 с')->assertDontSee('duration_seconds');
        $this->withSession(['admin_logged_in' => true])
            ->get(route('admin.python-test.index'))->assertOk()->assertSeeText('6 хв 08 с');
        $this->get(route('admin.python-test.show', $result))->assertOk()->assertSeeText('6 хв 08 с');
    }

    public function test_stale_attempts_missing_answers_and_invalid_options_are_rejected(): void
    {
        $oldId = $this->start();
        $id = $this->start();
        $answers = array_fill(0, 24, '0');
        $this->post(route('python-test.submit'), ['attempt_id' => $oldId, 'answers' => $answers])
            ->assertSessionHasErrors('attempt');

        $missing = array_slice($answers, 0, 23);
        $invalidAnswers = [
            $missing,
            $missing + [24 => '0'],
            [5 => '4'] + $answers,
            [5 => '+1'] + $answers,
            [5 => ['0', '1']] + $answers,
        ];
        foreach ($invalidAnswers as $invalid) {
            $this->postJson(route('python-test.submit'), ['attempt_id' => $id, 'answers' => $invalid])
                ->assertUnprocessable();
        }
        $this->assertDatabaseCount('python_test_results', 0);
    }

    public function test_only_admin_can_filter_results_and_review_answers(): void
    {
        foreach ([
            self::STUDENT,
            ['student_name' => 'Андрій', 'school_class' => '9-А', 'subgroup' => '2'],
            ['student_name' => 'Олена', 'school_class' => '9-Д', 'subgroup' => '1'],
        ] as $student) {
            $this->post(route('python-test.submit'), [
                'attempt_id' => $this->start($student), 'answers' => array_fill(0, 24, '0'),
            ])->assertRedirectToRoute('python-test.result');
        }

        $result = PythonTestResult::where('student_name', self::STUDENT['student_name'])->sole();
        $details = route('admin.python-test.show', $result);
        $this->get(route('admin.python-test.index'))->assertRedirectToRoute('admin.login');
        $this->get($details)->assertRedirectToRoute('admin.login');
        $this->get(route('admin.python-test.show', 999))->assertRedirectToRoute('admin.login');

        $this->withSession(['admin_logged_in' => true])
            ->get(route('admin.python-test.index', ['school_class' => '9-Д', 'subgroup' => '2']))
            ->assertOk()
            ->assertSeeText('Марія Коваль')
            ->assertDontSeeText('Андрій')
            ->assertDontSeeText('Олена')
            ->assertSee($details);
        $this->get($details)
            ->assertOk()
            ->assertSeeText('Марія Коваль')
            ->assertSeeText($result->answers[0]['question'])
            ->assertSeeText($result->answers[0]['selected'])
            ->assertSeeText($result->answers[0]['correct'])
            ->assertSeeText($result->answers[3]['code']);
    }

    private function start(array $student = self::STUDENT): string
    {
        $this->post(route('python-test.start'), $student)->assertRedirectToRoute('python-test.questions');

        return session('python_test.id');
    }
}
