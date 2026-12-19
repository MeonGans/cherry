<?php

namespace Tests\Feature;

use App\Services\Stars\ClassAccess;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

class StarsCoreTest extends TestCase
{
    private const ROOT = 'https://localhost/stars/';

    private $class;

    private $pat;

    private $codes;

    private $botToken;

    private $secret;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Http::fake(['https://api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 42]])]);
        $this->travelTo(now('UTC')->setDate(2026, 12, 19)->setTime(10, 0));
        $this->botToken = bin2hex(random_bytes(24));
        $this->secret = bin2hex(random_bytes(24));
        config(['stars.enabled' => true, 'stars.students' => true, 'stars.outbound' => false, 'stars.bot' => '7g',
            'stars.teacher' => 1, 'stars.activation' => bin2hex(random_bytes(32)), 'stars.webhook' => $this->secret,
            'stars.token' => $this->botToken, 'app.url' => 'https://localhost']);
        if (getenv('STARS_TEST_MYSQL') === '1') {
            // Opt in only on a pre-migrated throwaway server. Never use the host .env connection.
            config(['database.default' => 'stars_test', 'database.connections.stars_test' => [
                'driver' => 'mysql', 'host' => '127.0.0.1', 'port' => 33761, 'database' => 'stars_isolated',
                'username' => 'root', 'password' => getenv('STARS_TEST_PASSWORD'), 'charset' => 'utf8mb4',
                'collation' => 'utf8mb4_unicode_ci', 'prefix' => '', 'strict' => true,
            ]]);
            DB::beginTransaction();
        } else {
            $this->assertSame(':memory:', DB::connection()->getDatabaseName());
            $this->artisan('migrate')->assertSuccessful();
        }
        $this->class = ClassAccess::current();
    }

    protected function tearDown(): void
    {
        if (getenv('STARS_TEST_MYSQL') === '1' && $this->app) {
            DB::rollBack();
        }
        parent::tearDown();
    }

    private function admin(string $path, array $data = [], ?string $key = null, string $method = 'POST')
    {
        Auth::forgetGuards();

        return $this->withSession(['admin_logged_in' => true])->json($method, self::ROOT.'admin/'.$path, $data,
            ['Idempotency-Key' => $key ?? (string) Str::uuid()]);
    }

    private function api(string $path, ?array $data = null, ?string $token = null)
    {
        Auth::forgetGuards();

        return $this->json($data === null ? 'GET' : 'POST', self::ROOT.'api/human/'.$path, $data ?? [],
            ['Authorization' => 'Bearer '.($token ?? $this->pat)]);
    }

    private function roster(int $size, int $count): array
    {
        $courses = $students = $groups = [];
        foreach (range(1, $count + 1) as $n) {
            $code = sprintf('SYN%02d', $n);
            $courses[] = ['course_code' => $code, 'subject_key' => $code, 'title' => $code, 'is_enabled' => $n <= $count];
            $groups[$code] = '';
        }
        foreach (range(1, $size) as $i) {
            $assigned = $groups;
            if ($i === 30) {
                unset($assigned['SYN15']);
            }
            $this->codes[$i] = '00Ab'.bin2hex(random_bytes(12));
            $students[] = ['full_name' => "Synthetic $i", 'display_name' => "Test $i", 'activation_code' => $this->codes[$i], 'courses' => $assigned];
        }

        return compact('courses', 'students');
    }

    private function prepare(int $size = 1, int $count = 1): array
    {
        config(['stars.expected_students' => $size]);
        $this->admin('students/import', $this->roster($size, $count))->assertOk()->assertJsonPath('imported', $size);
        $response = $this->admin('sync-token')->assertOk();
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        $this->pat = $response->json('token');

        return $this->context();
    }

    private function context(): array
    {
        return $this->api('context')->assertOk()->json();
    }

    private function packet(array $marks): array
    {
        $ctx = $this->context();
        $students = [];
        foreach ($ctx['students'] as $row) {
            $courses = [];
            foreach ($row['courses'] as $course) {
                $courses[] = $course + ['marks' => $marks];
            }
            $students[] = ['student_id' => $row['student_id'], 'courses' => $courses];
        }
        $ctx['base_version'] = $ctx['sync_version'];
        unset($ctx['students'],$ctx['disabled_courses'],$ctx['sync_version']);

        return $ctx + ['run_uuid' => (string) Str::uuid(), 'students' => $students];
    }

    private function send(array $marks)
    {
        return $this->api('sync', $this->packet($marks))->assertOk();
    }

    private function publish()
    {
        return $this->admin('human/runs/'.$this->class->rows('human_runs')->latest('id')->value('id').'/publish');
    }

    private function verifySnapshot(string $uuid, bool $posted): void
    {
        $sql = file_get_contents(base_path('docs/Stars2.0/fixtures/verify_first_run.sql'));
        $queries = array_filter(array_map('trim', explode(';', preg_replace('/^--.*$/m', '', $sql))));
        $this->assertCount(4, $queries);
        if (DB::getDriverName() === 'sqlite') {
            DB::connection()->getPdo()->sqliteCreateFunction('UTC_TIMESTAMP', fn () => now('UTC')->toDateTimeString());
        }
        $result = [];
        foreach ($queries as $query) {
            $params = ['class_id' => $this->class->class_id];
            if (str_contains($query, ':run_uuid')) {
                $params['run_uuid'] = $uuid;
            }
            $result[] = DB::select($query, $params);
        }
        $this->assertEquals([30, 30, 0, $posted ? 3573 : 0, $posted ? 3573 : 0], array_values((array) $result[0][0]));
        $this->assertCount(1, $result[1]);
        $this->assertEquals([2026, 1, $posted ? 'applied' : 'preview', $posted ? 'confirmed' : 'preview', 30, 30, 3424, 104, 45, 3573, 3573,
            $posted ? 30 : 0, $posted ? 3573 : 0, 0], array_values((array) $result[1][0]));
        $this->assertEquals([882, 3, 0], array_values((array) $result[2][0]));
        $this->assertSame([], $result[3]);
    }

    public function test_synthetic_class_from_import_to_personal_balances(): void
    {
        $ctx = $this->prepare(30, 15);
        $fixture = fn ($name) => json_decode(file_get_contents(base_path("docs/Stars2.0/fixtures/human.$name.json")), true, flags: JSON_THROW_ON_ERROR);
        $data = $fixture('synthetic');
        foreach ($ctx['students'] as $i => $student) {
            $map[8001 + $i] = $student['student_id'];
        }
        foreach ($data['students'] as &$row) {
            $row['student_id'] = $map[$row['student_id']];
        }
        unset($row);
        foreach (['class_id', 'roster_version', 'config_version'] as $field) {
            $data[$field] = $ctx[$field];
        }
        $data['base_version'] = $ctx['sync_version'];
        $response = $this->api('sync', $data)->assertOk()->assertJsonPath('status', 'preview')
            ->assertJsonPath('numeric', 882)->assertJsonPath('total', 3573)->json();
        $this->verifySnapshot($data['run_uuid'], false);
        $this->assertSame(0, $this->class->rows('transactions')->count());
        $this->assertSame(0, $this->class->rows('notices')->count());
        foreach ($fixture('expected')['students'] as $expected) {
            $id = $map[$expected['student_id']];
            $r = $this->class->rows('human_revisions')->where('student_id', $id)->sole();
            foreach (['base_points', 'progress_points', 'streak_points'] as $field) {
                $this->assertSame($expected[$field], $r->$field);
            }
            $this->assertSame($expected['total'], $r->diff);
            foreach (['numeric' => 'number', 'na' => 'na'] as $field => $kind) {
                $this->assertSame($expected[$field], $this->class->rows('human_grades')->where('revision_id', $r->id)->where('mark_kind', $kind)->count());
            }
        }
        $this->publish()->assertOk()->assertJsonPath('total', 3573);
        $this->verifySnapshot($data['run_uuid'], true);
        $this->webhook(10, 101, $this->codes[1])->assertOk();
        $session = $this->postJson(self::ROOT.'mini/session', ['initData' => $this->signed(101)])->assertOk()->json('token');
        $headers = ['Authorization' => 'Bearer '.$session];
        $this->getJson(self::ROOT.'mini/me', $headers)->assertOk()->assertJsonPath('balance', $fixture('expected')['students'][0]['total']);
        $this->getJson(self::ROOT.'mini/history', $headers)->assertOk()->assertJsonCount(1, 'items')->assertJsonCount(15, 'items.0.detail.subjects');
        $this->api('sync', $data)->assertOk()->assertExactJson($response);
        $data['students'][0]['courses'][0]['marks'][] = 1;
        $this->api('sync', $data)->assertStatus(409);
        array_pop($data['students'][0]['courses'][0]['marks']);
        foreach ([false, true] as $reverse) {
            $data['run_uuid'] = (string) Str::uuid();
            $data['base_version'] = $this->context()['sync_version'];
            if ($reverse) {
                $data['students'] = array_reverse($data['students']);
            }
            $this->api('sync', $data)->assertOk()->assertJsonPath('unchanged_count', 30)->assertJsonPath('credited_count', 0);
        }
        foreach (['notices', 'transactions', 'human_revisions'] as $table) {
            $this->assertSame(30, $this->class->rows($table)->count());
        }
        $this->checkTotals();
        Http::assertNothingSent();
    }

    private function checkTotals(): void
    {
        foreach ($this->class->activeStudents()->get() as $s) {
            $tx = $this->class->rows('transactions')->where('student_id', $s->id);
            $this->assertEquals($s->balance, $tx->sum('delta'));
            $this->assertEquals($s->total_earned_stars, $tx->sum('earned_delta'));
        }
    }

    public function test_stars_failure_has_the_same_private_log_and_response_identifier(): void
    {
        $logged = [];
        \Illuminate\Support\Facades\Log::listen(function ($event) use (&$logged) {
            if ($event->message === 'Stars request failed') {
                $logged = $event->context;
            }
        });
        \Illuminate\Support\Facades\Route::get('stars/test-error', function () {
            throw new \ErrorException('file_put_contents(private-error-marker): Failed to open stream: Permission denied');
        })->name('stars.test-error');
        $response = $this->get(self::ROOT.'test-error')->assertStatus(500)->assertJsonPath('code', 'unavailable')
            ->assertDontSee('private-error-marker');
        $this->assertTrue(Str::isUuid($response->json('request_id')));
        $this->assertSame($response->json('request_id'), $logged['request_id']);
        $this->assertSame('stars.test-error', $logged['route']);
        $this->assertSame('permission_denied', $logged['write_failure']);
        $this->assertStringNotContainsString('private-error-marker', json_encode($logged));
    }

    public function test_release_file_preview_and_closed_bot_replay(): void
    {
        config(['stars.students' => false]);
        $this->withSession(['admin_logged_in' => true])->get(self::ROOT.'admin/students')->assertOk()->assertSee('Перевірити список');
        $this->get(self::ROOT.'admin/learning')->assertOk()->assertSee('Звірка HUMAN');
        $data = $this->roster(30, 15);
        foreach ($data['students'] as $i => &$row) {
            $row['alias'] = 'Test '.($i + 1);
        }
        unset($row);
        $columns = ['full_name' => 'full_name', 'display_name' => 'display_name', 'public_alias' => 'alias',
            'activation_code' => 'activation_code', 'courses' => 'courses'];
        $key = (string) Str::uuid();
        $upload = fn ($input, $params = ['preview' => 1]) => $this->post(self::ROOT.'admin/students/import', $params + [
            'file' => \Illuminate\Http\UploadedFile::fake()->createWithContent('test.json', json_encode($input)),
            'columns' => $columns, 'action_key' => $key,
        ], ['Accept' => 'application/json']);
        $bad = $data;
        array_pop($bad['students']);
        $upload($bad)->assertUnprocessable();
        foreach (['full_name', 'activation_code', 'alias'] as $column) {
            $bad = $data;
            $bad['students'][2][$column] = $data['students'][0][$column];
            $upload($bad)->assertUnprocessable()->assertJsonPath('message', fn ($text) => str_contains($text, '№'))->assertDontSee($this->codes[1]);
        }
        $proof = $upload($data)->assertOk()->assertJsonCount(30, 'students')->assertDontSee($this->codes[1])->json('proof');
        $changed = $data;
        $changed['students'][0]['activation_code'] .= 'x';
        $upload($changed, compact('proof'))->assertConflict();
        $this->assertSame(0, $this->class->rows('students')->count());
        $upload($data, compact('proof'))->assertOk()->assertJsonPath('imported', 30);
        $upload($data, compact('proof'))->assertOk();
        $this->assertSame(30, $this->class->rows('activation_codes')->count());
        $this->assertSame('Test 1', $this->class->activeStudents()->orderBy('id')->value('public_alias'));
        $this->postJson(self::ROOT.'bot/7g/webhook')->assertUnauthorized();
        $this->webhook(1, 101, $this->codes[1])->assertOk();
        config(['stars.students' => true]);
        $this->webhook(1, 101, $this->codes[1])->assertOk();
        $this->assertSame(0, $this->class->activeStudents()->whereNotNull('telegram_id')->count());
        $this->webhook(2, 101, $this->codes[1])->assertOk();
        $this->webhook(3, 102, $this->codes[2])->assertOk();
        $this->assertSame(2, $this->class->activeStudents()->whereNotNull('telegram_id')->count());
        Http::assertNothingSent();
    }

    public function test_release_extension_reader_packet_with_sanctum(): void
    {
        config(['stars.students' => false]);
        $data = $this->roster(30, 15);
        foreach ($data['courses'] as $i => &$course) {
            $codes[$course['course_code']] = $course['course_code'] = (string) (101 + $i);
        }
        unset($course);
        foreach ($data['students'] as $i => &$student) {
            $student['full_name'] = 'Synthetic Student '.($i + 1);
            $student['courses'] = array_fill_keys(array_values(array_intersect_key($codes, $student['courses'])), '');
        }
        unset($student);
        $this->admin('students/import', $data)->assertOk();
        $this->pat = $this->admin('sync-token')->assertOk()->json('token');
        $reader = new \Symfony\Component\Process\Process(['node', base_path('tests/stars-extension-packet.cjs')]);
        $reader->setInput(json_encode($this->context(), JSON_THROW_ON_ERROR))->mustRun();
        $packet = json_decode($reader->getOutput(), true, flags: JSON_THROW_ON_ERROR);
        $response = $this->api('sync', $packet)->assertOk()->assertJsonPath('total', 3573)->json();
        $this->api('sync', $packet)->assertExactJson($response);
        $this->verifySnapshot($packet['run_uuid'], false);
        $this->admin('sync-token', [], null, 'DELETE')->assertOk();
        $this->api('sync', $packet)->assertUnauthorized();
        $this->publish()->assertOk();
        $this->verifySnapshot($packet['run_uuid'], true);
        Http::assertNothingSent();
    }

    public function test_first_thematic_activates_pending_and_known_courses_only_after_complete_sync(): void
    {
        config(['stars.expected_students' => 4]);
        $data = $this->roster(4, 3);
        $data['courses'][1]['subject_key'] = 'informatics';
        $data['courses'][2]['subject_key'] = 'informatics_group2';
        foreach ($data['students'] as $i => &$row) {
            $row['courses'] = ['SYN01' => ''] + match ($i) {
                0 => ['SYN02' => '1'],
                1 => ['SYN03' => '2'],
                default => [],
            };
        }
        unset($row);
        $data['students'][2]['pending_courses'] = ['SYN02' => '1'];
        $bad = $data;
        $bad['students'][1]['pending_courses'] = ['SYN02' => '1'];
        $this->admin('students/import', $bad)->assertStatus(422);
        $this->admin('students/import', $data)->assertOk();
        $this->pat = $this->admin('sync-token')->assertOk()->json('token');
        $this->get(self::ROOT.'admin/students')->assertOk()->assertSee('Очікує оцінки');
        $waiting = $this->context()['students'][2];
        $this->assertSame(['SYN03'], $waiting['pending_courses'][0]['other_codes']);
        $this->assertCount(1, $waiting['courses']);
        $this->send([7])->assertJsonPath('status', 'preview')->assertJsonPath('total', 18);
        $this->publish()->assertOk();

        $packet = $this->packet([7]);
        foreach ([['SYN03', '2', [10]], ['SYN02', '2', [10]], ['SYN02', '1', []],
            ['SYN02', '1', [null]], ['SYN04', '', [10]], ['NEW', '', [10]]] as [$code, $group, $marks]) {
            $bad = $packet;
            $bad['students'][2]['courses'][] = ['course_code' => $code, 'subgroup' => $group, 'marks' => $marks];
            $this->api('sync', $bad)->assertStatus(422);
        }
        $packet['students'][2]['courses'][] = ['course_code' => 'SYN02', 'subgroup' => '1', 'marks' => [10]];
        $packet['students'][3]['courses'][] = ['course_code' => 'SYN03', 'subgroup' => '2', 'marks' => [9]];
        $partial = $packet;
        $partial['run_uuid'] = (string) Str::uuid();
        array_pop($partial['students'][0]['courses']);
        $this->api('sync', $partial)->assertOk()->assertJsonPath('status', 'review');
        $this->assertSame($waiting, $this->context()['students'][2]);
        $this->assertSame(7, $this->class->rows('human_roster')->count());
        $this->assertEquals(18, $this->class->rows('transactions')->sum('delta'));

        $response = $this->api('sync', $packet)->assertOk()->assertJsonPath('credited_count', 2)
            ->assertJsonPath('added_courses.0.subgroup', '1')->assertJsonPath('added_courses.1.subgroup', '2')->json();
        $this->api('sync', $packet)->assertExactJson($response);
        $this->get(self::ROOT.'admin/learning')->assertOk()->assertSee('Додані курси учнів');
        $this->assertSame(8, $this->class->rows('human_roster')->count());
        $this->assertSame([], $this->context()['students'][2]['pending_courses']);
        $packet['run_uuid'] = (string) Str::uuid();
        $this->api('sync', $packet)->assertStatus(409);
        $packet['base_version'] = $response['sync_version'];
        $this->api('sync', $packet)->assertOk()->assertJsonPath('unchanged_count', 4);
        $packet['run_uuid'] = (string) Str::uuid();
        array_pop($packet['students'][2]['courses']);
        $this->api('sync', $packet)->assertOk()->assertJsonPath('status', 'review');
        $this->assertEquals(28, $this->class->rows('transactions')->sum('delta'));
        Http::assertNothingSent();
    }

    public function test_teacher_can_correct_only_an_unconfirmed_group_and_must_refresh_the_snapshot(): void
    {
        config(['stars.expected_students' => 3]);
        $data = $this->roster(3, 3);
        $data['courses'][1]['subject_key'] = 'informatics';
        $data['courses'][2]['subject_key'] = 'informatics_group2';
        $data['students'][0]['courses'] = ['SYN01' => '', 'SYN02' => '1'];
        $data['students'][1]['courses'] = ['SYN01' => '', 'SYN03' => '2'];
        $data['students'][2]['courses'] = ['SYN01' => ''];
        $data['students'][2]['pending_courses'] = ['SYN02' => '1'];
        $this->admin('students/import', $data)->assertOk();
        $this->pat = $this->admin('sync-token')->assertOk()->json('token');
        $this->send([7]);
        $term = $this->class->term();
        $id = $this->context()['students'][2]['student_id'];
        $ids = $this->class->rows('human_courses')->pluck('id', 'course_code');
        $path = 'students/'.$id.'/pending/'.$ids['SYN02'];
        $input = ['term_id' => $term->id, 'sync_version' => $term->sync_version, 'confirmed' => 1,
            'choice' => $ids['SYN03'].'-2'];
        $this->admin($path, ['choice' => $ids['SYN01'].'-'] + $input, null, 'PUT')->assertStatus(422);
        $this->admin($path, $input, null, 'PUT')->assertOk()->assertJsonPath('subgroup', '2');
        $this->admin($path, $input, null, 'PUT')->assertStatus(409);
        $this->publish()->assertStatus(409);
        $this->assertSame('SYN03', $this->context()['students'][2]['pending_courses'][0]['course_code']);
        $packet = $this->packet([7]);
        $packet['students'][2]['courses'][] = ['course_code' => 'SYN03', 'subgroup' => '2', 'marks' => [10, 11, 12]];
        $this->api('sync', $packet)->assertOk()->assertJsonPath('status', 'preview');
        $this->publish()->assertOk();
        $this->assertSame(3, $this->class->rows('achievement_progress')->where('student_id', $id)->where('badge_no', 2)->value('peak_value'));
        $input['sync_version'] = $this->class->term()->sync_version;
        $this->admin('students/'.$id.'/pending/'.$ids['SYN03'], $input, null, 'PUT')->assertStatus(409);
        Http::assertNothingSent();
    }

    public function test_release_story_from_grades_to_next_exchange(): void
    {
        $this->prepare();
        $this->send([...array_fill(0, 14, 12), 9, 1])->assertJsonPath('total', 150);
        $this->get(self::ROOT.'admin/learning')->assertOk()->assertSee($this->class->rows('human_runs')->value('run_uuid'))->assertSee('База 145');
        $this->publish()->assertOk();
        $rows = fn ($name) => $this->class->rows($name);
        $check = function ($balance, $limit, $earned) use ($rows) {
            $student = $this->class->activeStudents()->sole();
            $period = \App\Services\Stars\SemesterService::current($this->class);
            $this->assertSame([$balance, $limit, $earned], [$student->balance,
                (int) $rows('transactions')->where('limit_semester_id', $period->id)->sum('limit_delta'), $student->total_earned_stars]);
            $this->checkTotals();
        };
        $check(150, 150, 150);
        $event = $rows('wheel_events')->value('id');
        $exchange = $rows('exchanges')->value('id');
        $wheel = "wheel/events/$event";
        $this->admin("$wheel/exchange", ['name' => 'Alpha', 'opens_at' => '2026-12-21T10:00', 'closes_at' => '2026-12-21T16:00',
            'wheel_starts_at' => '2026-12-21T16:00', 'ticket_price' => 30, 'version' => 1, 'status' => 'scheduled'], null, 'PUT')->assertOk();
        $items = $rows('items')->where('channel', 'wheel')->pluck('id')->all();
        foreach ([['kind' => 'chest', 'items' => $items], ['kind' => 'stars', 'stars_amount' => 50]] as $stock) {
            $this->admin("$wheel/prizes", $stock + ['quantity' => 1], null, 'PUT')->assertOk();
        }
        $frame = $rows('items')->where('sku', 'forest/frame/1')->value('id');
        $this->admin('shop/discounts', ['item_id' => $frame, 'percent' => 20,
            'start' => '2026-12-21T10:00', 'end' => '2026-12-21T16:00'])->assertOk();
        $this->travelTo(\Carbon\Carbon::parse('2026-12-21 13:59:59 UTC'));
        $this->webhook(1, 101, $this->codes[1])->assertOk();
        $token = $this->postJson(self::ROOT.'mini/session', ['initData' => $this->signed(101)])->assertOk()->json('token');
        $mini = fn ($path, $data = null) => $this->json($data === null ? 'GET' : 'POST', self::ROOT.'mini/'.$path, $data ?? [],
            ['Authorization' => 'Bearer '.$token, 'Idempotency-Key' => (string) Str::uuid()]);
        $item = collect($mini('profile')->assertOk()->json('items'))->firstWhere('item_id', $frame);
        $order = $mini('shop', ['items' => [['item_id' => $frame, 'quote' => $item['quote']]], 'total' => 12, 'balance' => 150])
            ->assertOk()->json('transaction_id');
        $check(138, 150, 150);
        $this->admin("shop/orders/$order/refund", ['lines' => [$rows('order_lines')->sole()->id], 'total' => 12, 'confirmed' => 1])->assertOk();
        $check(150, 150, 150);
        $mini("exchanges/$exchange/tickets", ['quantity' => 4, 'ticket_price' => 30, 'version' => 2])->assertOk();
        $check(30, 30, 150);
        $this->travel(1)->second();
        $mini('me')->assertOk()->assertJsonPath('available', 0);
        $check(30, 0, 150);
        $this->admin("$wheel/start")->assertOk();
        // One of each kind in the isolated pool. Both orders give the same totals.
        for ($i = 0; $i < 4; $i++) {
            $ticket = ['ticket_id' => $rows('tickets')->where('status', 'current')->sole()->id];
            if ($i < 2) {
                $spin = $this->admin("$wheel/spin", $ticket)->assertOk()->json('spin_id');
                $this->admin("$wheel/shown", $ticket)->assertOk();
                $this->admin("wheel/spins/$spin/claim")->assertOk();
            } else {
                $this->admin("$wheel/skip", $ticket)->assertOk();
            }
        }
        $this->assertSame(1, $rows('inventory')->whereIn('item_id', $items)->count());
        $check(80, 50, 200);
        $preview = $this->admin("$wheel/preview", [], null, 'GET')->assertOk()->assertJsonPath('total', 60)->json();
        $this->admin("$wheel/finish", $preview + ['confirmed' => 1])->assertOk();
        $check(140, 110, 200);
        $mini('me')->assertJsonPath('available', 0);
        $next = $this->admin('wheel/events', ['semester_id' => $rows('exchanges')->value('next_semester_id'), 'name' => 'Next'])->assertOk()->json('event_id');
        $this->admin("wheel/events/$next/exchange", ['name' => 'Next', 'opens_at' => '2026-12-21T16:00',
            'closes_at' => '2026-12-22T16:00', 'ticket_price' => 30, 'version' => 0, 'status' => 'scheduled'], null, 'PUT')->assertOk();
        $mini('tickets')->assertOk()->assertJsonPath('offer.available', 3);
        Http::assertNothingSent();
    }

    public function test_progress_replay_and_combined_first_activation(): void
    {
        config(['stars.progress.subjects.5' => 'SYN01']);
        $id = $this->prepare()['students'][0]['student_id'];
        $this->send([8, 10, 'NA', 11, 12, 6]);
        $this->assertSame(0, $this->class->rows('achievement_progress')->count());
        $this->publish()->assertOk();
        $this->assertSame(0, $this->class->rows('outbox')->count());
        $first = $this->class->rows('achievement_progress')->where('badge_no', 5)->sole();
        $this->assertSame(3, $first->peak_value);
        $this->assertSame(0, $first->current_value);
        $this->send([6]);
        $revision = $this->class->rows('human_revisions')->where('status', 'pending')->sole();
        $this->admin("human/revisions/$revision->id/decision", ['decision' => 'confirm'])->assertOk();
        $preview = \App\Services\Stars\Progress::preview($this->class, $id);
        $this->assertSame(0, $preview[11]['current_value']);
        $this->assertSame(3, $preview[11]['peak_value']);
        $this->assertSame($first->first_action_id, $preview[5]['first_action_id']);
        $this->assertSame($first->first_met_at, $preview[10]['first_met_at']);
        $this->assertSame(2, $preview[12]['current_value']);
        $this->assertGreaterThan(2, $preview[12]['peak_value']);
        $this->assertSame(0, $this->class->rows('achievement_awards')->count());
        $this->webhook(1, 101, $this->codes[1])->assertOk();
        $this->webhook(1, 101, $this->codes[1])->assertOk();
        $box = $this->class->rows('outbox')->sole();
        $this->assertSame('activation', $box->kind);
        $msg = \App\Services\Stars\Scheduling\Message::build($this->class, $this->class->activeStudents()->find($id), $box);
        $this->assertStringContainsString('семестр 1</b>', $msg['text']);
        $this->assertStringContainsString('Разом за семестр · 2 ⭐', $msg['text']);
        $this->assertStringNotContainsString('SYN01', $msg['text']);
        Http::assertNothingSent();
    }

    public function test_revision_decisions_and_zero_diff(): void
    {
        $this->prepare();
        $this->send([7, 7, 7]);
        $this->publish()->assertOk();
        $this->send([7, 9, 7])->assertJsonPath('credited_count', 1);
        $this->assertEquals([9, 3], $this->class->rows('transactions')->orderBy('id')->pluck('delta')->all());
        $this->send([7, 7, 7])->assertJsonPath('review_count', 1);
        $pending = $this->class->rows('human_revisions')->where('status', 'pending')->sole();
        $path = "human/revisions/$pending->id/decision";
        $this->admin($path, ['decision' => 'defer'])->assertOk();
        $this->send([7, 7, 7]);
        $this->assertSame(3, $this->class->rows('human_revisions')->count());
        $this->assertSame(12, $this->class->activeStudents()->value('balance'));
        $this->send([7, 9, 7]);
        $this->admin($path, ['decision' => 'confirm'])->assertStatus(409);
        $this->send([11, 10])->assertJsonPath('review_count', 1);
        $new = $this->class->rows('human_revisions')->where('status', 'pending')->sole();
        $this->admin("human/revisions/$new->id/decision", ['decision' => 'confirm'])->assertOk();
        $this->send([12, 7]);
        $this->assertSame(3, $this->class->rows('transactions')->count());
        $this->assertSame(0, $this->class->rows('human_revisions')->where('status', 'confirmed')->latest('id')->value('diff'));
        $this->checkTotals();
    }

    public function test_activated_student_receives_human_credit_and_manual_balance_changes(): void
    {
        $id = $this->prepare()['students'][0]['student_id'];
        $this->webhook(1, 101, $this->codes[1])->assertOk();
        config(['stars.outbound' => true]);
        \Illuminate\Support\Facades\Queue::fake();
        $this->send([11]);
        $this->publish()->assertOk();
        foreach ([3, -15] as $amount) {
            $data = ['students' => [$id], 'amount' => $amount, 'confirmed' => true, 'note' => 'Test'];
            foreach ([1, 2] as $_) {
                $this->admin('ledger/grants', $data, "adjust-$amount")->assertOk();
            }
        }
        $student = $this->class->activeStudents()->sole();
        $this->assertSame(-5, $student->balance);
        $this->assertSame(10, $student->total_earned_stars);
        $this->assertEquals(-5, $this->class->rows('transactions')->sum('limit_delta'));
        $this->checkTotals();
        $this->get(self::ROOT.'admin/ledger')->assertOk()->assertSee('У черзі з');
        config(['stars.outbound' => false]);
        $this->get(self::ROOT.'admin/ledger')->assertOk()->assertSee('Надсилання вимкнено на сервері');
        config(['stars.outbound' => true]);
        $boxes = $this->class->rows('outbox')->orderBy('id')->get();
        $this->assertCount(3, $boxes);
        foreach (['За навчання', 'Зірки від учителя · +3 ⭐', 'Списання · −15 ⭐'] as $i => $line) {
            $body = \App\Services\Stars\Scheduling\Message::build($this->class, $student, $boxes[$i]);
            $this->assertStringContainsString($line, $body['text']);
            $this->assertSame('HTML', $body['parse_mode']);
            $this->assertStringNotContainsString('Test', $body['text']);
        }
        if (! DB::transactionLevel()) {
            \Illuminate\Support\Facades\Queue::assertPushed(\App\Jobs\StarsDelivery::class, 3);
            foreach ($boxes as $box) {
                (new \App\Jobs\StarsDelivery($box->id))->handle(app(\App\Services\Stars\TelegramClient::class));
            }
            Http::assertSentCount(3);
            $this->assertSame(3, $this->class->rows('outbox')->where('status', 'sent')->count());
            $this->get(self::ROOT.'admin/ledger')->assertOk()->assertSee('Надіслано в Telegram');
        }
    }

    public function test_debt_and_idempotent_manual_grants(): void
    {
        $ctx = $this->prepare();
        $this->send([11]);
        $this->publish()->assertOk();
        // Prior spending is a fixture, not a shop endpoint.
        $tx = (array) $this->class->rows('transactions')->sole();
        unset($tx['id']);
        $this->class->rows('transactions')->insert(array_replace($tx, ['kind' => 'shop', 'business_key' => random_bytes(32),
            'delta' => -5, 'earned_delta' => 0, 'limit_delta' => 0, 'balance_after' => 2]));
        $this->class->rows('students')->update(['balance' => 2]);
        $this->send([6]);
        $id = $this->class->rows('human_revisions')->where('status', 'pending')->value('id');
        $path = "human/revisions/$id/decision";
        $this->admin($path, ['decision' => 'defer'])->assertOk();
        $this->assertSame(2, $this->class->activeStudents()->value('balance'));
        foreach ([1, 2] as $_) {
            $this->admin($path, ['decision' => 'confirm'], 'decision')->assertOk();
        }
        $this->admin($path, ['decision' => 'confirm'])->assertStatus(409);
        $this->assertSame(-3, $this->class->activeStudents()->value('balance'));
        $grant = ['students' => [$ctx['students'][0]['student_id']], 'amount' => 6, 'note' => 'Test', 'confirmed' => true];
        foreach ([1, 2] as $_) {
            $this->admin('ledger/grants', $grant, 'grant')->assertOk();
        }
        $this->assertSame(3, $this->class->activeStudents()->value('balance'));
        $grant['amount'] = 8;
        $this->admin('ledger/grants', $grant, 'grant')->assertStatus(409);
        $this->checkTotals();
    }

    public function test_ambiguous_import_and_incomplete_or_stale_snapshots(): void
    {
        config(['stars.expected_students' => 2]);
        $input = $this->roster(2, 2);
        $input['students'][1]['activation_code'] = $this->codes[1];
        $this->admin('students/import', $input)->assertStatus(422);
        $this->assertSame(0, $this->class->activeStudents()->count());
        $this->prepare(2, 2);
        $data = $this->packet([7, 7, 7]);
        foreach (['student', 'course', 'duplicate', 'unknown', 'disabled', 'foreign', 'extra'] as $case) {
            $bad = $data;
            $bad['run_uuid'] = (string) Str::uuid();
            switch ($case) {
                case 'student': array_pop($bad['students']);
                    break;
                case 'course': array_pop($bad['students'][0]['courses']);
                    break;
                case 'duplicate': $bad['students'][] = $bad['students'][0];
                    break;
                case 'unknown': $bad['students'][0]['courses'][0]['marks'][] = '?';
                    break;
                case 'disabled': $bad['students'][0]['courses'][0]['course_code'] = 'SYN03';
                    break;
                case 'foreign': $bad['class_id']++;
                    break;
                case 'extra': $bad['students'][0]['total'] = 100;
                    break;
            }
            $response = $this->api('sync', $bad);
            if (in_array($case, ['student', 'course'])) {
                $response->assertOk()->assertJsonPath('status', 'review');
            } else {
                $response->assertStatus($case === 'foreign' ? 404 : 422);
            }
        }
        $this->assertSame(0, $this->class->rows('human_grades')->count());
        $this->api('sync', $data)->assertOk();
        $data['run_uuid'] = (string) Str::uuid();
        $this->api('sync', $data)->assertStatus(409);
        $course = $this->class->rows('human_courses')->where('course_code', 'SYN01')->value('id');
        $this->admin("human/courses/$course", ['is_enabled' => 0, 'config_version' => $data['config_version']], null, 'PUT')->assertOk();
        $this->publish()->assertStatus(409);
        $this->assertCount(1, $this->context()['students'][0]['courses']);
        $this->assertSame(0, $this->class->rows('transactions')->count());
    }

    public function test_permissions_and_token_lifecycle(): void
    {
        $this->get(self::ROOT.'admin')->assertRedirect(route('admin.login'));
        $this->prepare();
        Auth::forgetGuards();
        $this->getJson(self::ROOT.'api/human/context')->assertUnauthorized();
        $this->postJson(self::ROOT.'admin/human/runs/1/publish', [], ['Authorization' => 'Bearer '.$this->pat, 'Idempotency-Key' => 'abc'])->assertForbidden();
        $this->getJson('https://localhost/api/user', ['Authorization' => 'Bearer '.$this->pat])->assertForbidden();
        $other = $this->class->createToken('other', ['*']);
        $this->api('context', null, $other->plainTextToken)->assertUnauthorized();
        $next = $this->admin('sync-token')->assertOk()->json('token');
        $this->api('context')->assertUnauthorized();
        $this->api('context', null, $next)->assertOk();
        $this->admin('sync-token', [], null, 'DELETE')->assertOk();
        $this->api('context', null, $next)->assertUnauthorized();
        $this->assertTrue($this->class->tokens()->whereKey($other->accessToken->id)->exists());
        $this->pat = $this->admin('sync-token')->assertOk()->json('token');
        $this->travel(31)->days();
        $this->api('context')->assertUnauthorized();
    }

    private function webhook(int $update, int $id, string $text, string $type = 'private')
    {
        return $this->postJson(self::ROOT.'bot/7g/webhook', [
            'update_id' => $update, 'message' => ['from' => ['id' => $id], 'chat' => compact('type', 'id'), 'text' => $text],
        ], ['X-Telegram-Bot-Api-Secret-Token' => $this->secret]);
    }

    private function signed(int $id, int $offset = 0): string
    {
        $fields = ['auth_date' => now()->timestamp + $offset, 'signature' => 'a+b==', 'user' => json_encode(['id' => $id])];
        $key = hash_hmac('sha256', $this->botToken, 'WebAppData', true);
        $fields['hash'] = hash_hmac('sha256', urldecode(http_build_query($fields, '', "\n")), $key);

        return http_build_query($fields);
    }

    public function test_start_shows_welcome_before_pin_and_skips_pin_after_activation(): void
    {
        $this->prepare();
        config(['stars.outbound' => true]);
        $this->webhook(1, 101, '/start')->assertOk();
        $this->webhook(1, 101, '/start')->assertOk();
        Http::assertSentCount(2);
        $photo = Http::recorded()[0][0];
        $this->assertStringEndsWith('/sendPhoto', $photo->url());
        $this->assertTrue($photo->hasFile('photo', file_get_contents(resource_path('stars_bot_welcome.png')), 'stars_bot_welcome.png'));
        $fields = array_column($photo->data(), 'contents', 'name');
        $this->assertSame('101', (string) $fields['chat_id']);
        $this->assertSame('HTML', $fields['parse_mode']);
        $this->assertStringContainsString('Світлячки', $fields['caption']);
        $this->assertStringNotContainsString('PIN', $fields['caption']);
        $this->assertLessThan(1024, mb_strlen($fields['caption']));
        $prompt = Http::recorded()[1][0];
        $this->assertStringEndsWith('/sendMessage', $prompt->url());
        $this->assertStringContainsString('PIN-код активації', $prompt['text']);
        $this->assertNull($this->class->activeStudents()->value('telegram_id'));

        $this->webhook(2, 101, $this->codes[1])->assertOk();
        $this->assertStringContainsString('<b>Твій кабінет готовий!</b>', Http::recorded()[3][0]['text']);
        $this->webhook(3, 101, '/start')->assertOk();
        $restart = Http::recorded()->take(-3)->values();
        $this->assertStringEndsWith('/setChatMenuButton', $restart[0][0]->url());
        $this->assertStringEndsWith('/sendPhoto', $restart[1][0]->url());
        $this->assertStringContainsString('Мій баланс', $restart[2][0]['text']);
        $this->assertSame(1, Http::recorded(fn ($r) => str_ends_with($r->url(), '/sendMessage') && str_contains($r['text'], 'PIN'))->count());
    }

    public function test_invalid_pin_and_returning_student_replies_are_private_and_formatted(): void
    {
        $this->prepare();
        config(['stars.outbound' => true]);
        $this->webhook(1, 101, 'bad-code')->assertOk();
        $invalid = Http::recorded()->last()[0];
        $this->assertSame('HTML', $invalid['parse_mode']);
        $this->assertStringContainsString('Не вдалося активувати', $invalid['text']);
        $this->assertStringNotContainsString('bad-code', $invalid['text']);
        $this->webhook(2, 101, $this->codes[1])->assertOk();
        $this->webhook(3, 101, 'Мій кабінет')->assertOk();
        $this->assertSame(1, Http::recorded(fn ($r) => str_contains($r['text'] ?? '', 'Твій кабінет готовий'))->count());
        $last = Http::recorded()->last()[0];
        $this->assertSame(self::ROOT.'app', $last['reply_markup']['inline_keyboard'][0][0]['web_app']['url']);
    }

    public function test_private_activation_and_owner_access(): void
    {
        $ctx = $this->prepare(2);
        $this->send([10, 11, 12]);
        $this->postJson(self::ROOT.'bot/7g/webhook')->assertUnauthorized();
        $this->webhook(1, 101, $this->codes[1], 'group')->assertStatus(422);
        $this->webhook(1, 101, strtolower($this->codes[1]))->assertOk();
        $this->assertNull($this->class->activeStudents()->value('telegram_id'));
        $this->webhook(2, 101, $this->codes[1])->assertOk();
        $this->webhook(2, 102, $this->codes[2])->assertOk();
        $this->webhook(3, 102, $this->codes[1])->assertOk();
        $this->assertSame(1, $this->class->activeStudents()->whereNotNull('telegram_id')->count());
        $this->assertSame(3, $this->class->rows('bot_updates')->count());
        Http::assertNothingSent();
        $signed = $this->signed(101);
        $login = fn ($raw) => $this->postJson(self::ROOT.'mini/session', ['initData' => $raw]);
        foreach ([$this->signed(101, -301), $this->signed(101, 31), $signed.'a', $signed.'&user=1', $signed.'&bad=%xx'] as $bad) {
            $login($bad)->assertUnauthorized();
        }
        $auth = ['Authorization' => 'Bearer '.$login($signed)->assertOk()->json('token')];
        $login(implode('&', array_reverse(explode('&', $signed))))->assertUnauthorized();
        $this->getJson(self::ROOT.'mini/me', $auth)->assertOk()->assertJsonPath('published', false)->assertJsonPath('balance', 0);
        $this->getJson(self::ROOT.'mini/history', $auth)->assertExactJson(['items' => []]);
        $this->publish()->assertOk();
        $this->getJson(self::ROOT.'mini/me', $auth)->assertOk()->assertJsonPath('balance', 30)->assertJsonPath('available', 0);
        $foreign = $this->class->rows('transactions')->where('student_id', $ctx['students'][1]['student_id'])->value('id');
        $this->getJson(self::ROOT.'mini/history?transaction_id='.$foreign, $auth)->assertNotFound();
        $this->getJson(self::ROOT.'mini/history', $auth)->assertOk()->assertJsonCount(1, 'items')->assertJsonPath('items.0.delta', 30);
        config(['stars.outbound' => true]);
        $this->webhook(4, 101, 'Мій баланс')->assertOk();
        Http::assertSentCount(1);
        Http::assertSent(fn ($req) => $req['parse_mode'] === 'HTML' && str_contains($req['text'], '<b>Мій баланс · 30 ⭐</b>')
            && str_contains($req['text'], 'Обмін зірок на квитки зараз закритий'));
        $id = $ctx['students'][0]['student_id'];
        $this->admin("students/$id/rebind", ['confirmed' => true, 'activation_code' => bin2hex(random_bytes(24))])->assertOk();
        $this->getJson(self::ROOT.'mini/me', $auth)->assertUnauthorized();
        $this->checkTotals();
    }

    public function test_stars_admin_navigation_session_and_class_boundaries(): void
    {
        config(['stars_lab.enabled' => true]);
        $this->get(self::ROOT.'admin')->assertRedirect(route('admin.login'));
        $this->get(self::ROOT.'admin/wheel/products')->assertRedirect(route('admin.login'));
        $this->withSession(['admin_logged_in' => true]);
        $camp = $this->get('https://localhost/products')->assertOk()->assertSee('Stars 2.0')->assertDontSee('assets/stars/admin.css')->getContent();
        $this->assertSame(1, substr_count($camp, '/stars/admin'));
        foreach (['', '/students', '/ledger', '/learning', '/games', '/shop', '/settings', '/wheel', '/wheel/products'] as $suffix) {
            $url = self::ROOT.'admin'.$suffix;
            $this->get($url)->assertOk()->assertSee('assets/stars/admin.css')->assertSee('До CherryCamp')
                ->assertSee('У тестовий режим')->assertDontSee('Тестові інструменти')->assertDontSee('data-stars-lab')
                ->assertDontSee('delivery_on')->assertDontSee('lab#notifications')
                ->assertSee('aria-current="page"', false)->assertSee('Мініігри')->assertDontSee('Товари CherryCamp');
            $this->getJson($url.'?class_id=99999')->assertNotFound();
            $this->getJson($url, ['Authorization' => 'Bearer student-token'])->assertForbidden();
        }
        $this->postJson(self::ROOT.'admin/wheel/products', [], ['Authorization' => 'Bearer student-token'])->assertForbidden();
        $this->get('http://localhost/stars/admin')->assertForbidden();
        $this->get(self::ROOT.'admin/lab')->assertNotFound();
        $this->get(self::ROOT.'admin/lab/messages')->assertNotFound();
        $this->postJson(self::ROOT.'admin/lab/messages/credit')->assertNotFound();
        $this->get(self::ROOT.'sample')->assertNotFound();
        $this->get(self::ROOT.'admin')->assertDontSee('Приклади сповіщень');
        $this->postJson(self::ROOT.'admin/lab', ['scenario' => 'delivery_on'])->assertNotFound();
        config(['stars_lab.enabled' => false]);
        $this->get(self::ROOT.'admin')->assertOk()->assertDontSee('У тестовий режим');
    }

    public function test_blade_and_feature_switches(): void
    {
        $this->prepare();
        $this->send([7, 8, 9]);
        $this->get(self::ROOT.'app')->assertOk()->assertDontSee('Synthetic');
        config(['stars.students' => false]);
        $this->get(self::ROOT.'app')->assertNotFound();
        foreach (['admin', 'admin/students', 'admin/learning', 'admin/ledger'] as $route) {
            $this->withSession(['admin_logged_in' => true])->get(self::ROOT.$route)->assertOk()->assertSee('Stars');
        }
        config(['stars.enabled' => false]);
        $this->get(self::ROOT.'admin')->assertNotFound();
    }

    public function test_group_grant_and_malformed_requests_do_not_partially_post(): void
    {
        $ids = array_column($this->prepare(12)['students'], 'student_id');
        $data = ['students' => $ids, 'amount' => 5, 'confirmed' => true, 'note' => 'Together'];
        $this->admin('ledger/grants', $data)->assertStatus(409);
        $this->send([]);
        $this->publish()->assertOk();
        foreach ([0, '-0', -1000001, 1000001, '1.5'] as $bad) {
            $this->admin('ledger/grants', ['amount' => $bad] + $data)->assertStatus(422);
        }
        $this->admin('ledger/grants', ['students' => [$ids[0], $ids[0]]] + $data)->assertStatus(422);
        $this->admin('ledger/grants', ['students' => [$ids[0], 999999]] + $data)->assertNotFound();
        $this->assertSame(0, $this->class->rows('transactions')->count());
        $this->admin('ledger/grants', $data)->assertOk()->assertJsonPath('total', 60);
        $this->assertSame(12, $this->class->rows('transactions')->count());
        $this->assertSame(1, $this->class->rows('transactions')->distinct()->count('action_id'));
        $this->checkTotals();
        $this->get(self::ROOT.'admin/ledger')->assertOk()->assertSee('Together')->assertSee('Очікує активації бота');
    }

    public function test_file_fallback_replay_and_course_changes_need_review(): void
    {
        $this->prepare(2, 2);
        $this->class->rows('human_roster')->where('student_id', $this->class->activeStudents()->max('id'))->update(['subgroup' => '2']);
        $packet = $this->packet([6, 7, 8]);
        $upload = \Illuminate\Http\UploadedFile::fake()->createWithContent('snapshot.json', json_encode($packet));
        $this->withSession(['admin_logged_in' => true])->post(self::ROOT.'admin/human/file', ['file' => $upload], ['Accept' => 'application/json'])
            ->assertOk()->assertJsonPath('total', 40);
        $this->api('sync', $packet)->assertOk()->assertJsonPath('status', 'preview');
        $this->assertSame(1, $this->class->rows('human_runs')->count());
        $this->publish()->assertOk();
        $id = $this->class->rows('human_courses')->where('course_code', 'SYN02')->value('id');
        $this->admin("human/courses/$id", ['config_version' => $packet['config_version'], 'is_enabled' => false], null, 'PUT')->assertOk();
        foreach ($this->context()['students'] as $student) {
            $this->assertCount(1, $student['courses']);
        }
        $this->send([8, 7, 6])->assertJsonPath('review_count', 2);
        $this->assertEquals(40, $this->class->rows('transactions')->sum('delta'));
        $this->assertSame(2, $this->class->rows('human_revisions')->where('status', 'pending')->count());
        $this->get(self::ROOT.'admin/ledger')->assertOk()->assertSee('Відкласти');
    }

    public function test_time_limits_and_reversible_access_gates(): void
    {
        $this->prepare();
        for ($i = 1; $i <= 5; $i++) {
            $this->webhook($i, 202, 'incorrect')->assertOk();
        }
        $this->webhook(6, 202, $this->codes[1])->assertStatus(429);
        $this->travel(61)->seconds();
        $this->webhook(6, 202, $this->codes[1])->assertOk();
        $this->assertNull($this->class->activeStudents()->sole()->telegram_id);
        $this->webhook(7, 101, $this->codes[1])->assertOk();
        $token = $this->postJson(self::ROOT.'mini/session', ['initData' => $this->signed(101)])->assertOk()->json('token');
        $this->travel(61)->minutes();
        $this->getJson(self::ROOT.'mini/me', ['Authorization' => 'Bearer '.$token])->assertUnauthorized();
        $this->travelTo(\Carbon\Carbon::parse('2026-12-20 22:10:00', 'UTC'));
        $this->getJson(self::ROOT.'mini/me')->assertStatus(503)->assertHeader('Retry-After', '300')->assertJsonPath('code', 'maintenance');
        $this->get(self::ROOT.'app')->assertStatus(503);
        $this->travel(5)->minutes();
        $this->get(self::ROOT.'app')->assertOk();
        Http::assertNothingSent();
    }

    public function test_class_bound_pat_abilities_and_host_routes(): void
    {
        $this->prepare();
        $this->class->tokens()->update(['abilities' => json_encode(['*'])]);
        $this->api('context')->assertForbidden();
        config(['stars.teacher' => 99]);
        $this->admin('sync-token')->assertForbidden();
        $this->api('context')->assertForbidden();
        config(['stars.enabled' => false]);
        DB::table('products')->insert(['name' => 'Synthetic', 'quantity' => 3, 'value' => 5]);
        $this->get('https://localhost/fortune')->assertOk();
        $this->get('https://localhost/fortune-2')->assertOk();
        $this->assertEquals(3, DB::table('products')->where('name', 'Synthetic')->value('quantity'));
    }

    public function test_invariant_failure_rolls_back_decision_and_allows_retry(): void
    {
        $this->prepare();
        $this->send([10, 11, 12]);
        $this->publish()->assertOk();
        $this->send([7, 7, 7]);
        $row = $this->class->rows('human_revisions')->where('status', 'pending')->sole();
        $path = "human/revisions/$row->id/decision";
        $this->class->rows('students')->update(['balance' => 1]);
        $this->admin($path, ['decision' => 'confirm'], 'decision')->assertStatus(409);
        $this->assertSame(1, $this->class->rows('transactions')->count());
        $this->assertSame('pending', $this->class->rows('human_revisions')->find($row->id)->status);
        $this->class->rows('students')->update(['balance' => 30]);
        $this->admin($path, ['decision' => 'confirm'], 'decision')->assertOk();
        $this->checkTotals();
    }

    public function test_interrupted_publication_rolls_back_and_same_key_can_finish(): void
    {
        $this->prepare(3);
        $this->send([10, 11, 12]);
        $run = $this->class->rows('human_runs')->sole();
        $url = "human/runs/$run->id/publish";
        $this->class->rows('students')->update(['balance' => 1]);
        $this->admin($url, [], 'publish')->assertConflict();
        $this->class->rows('students')->update(['balance' => 0]);
        $writes = 0;
        DB::listen(function ($query) use (&$writes) {
            if (str_starts_with($query->sql, 'insert into') && str_contains($query->sql, 'stars_notices') && ++$writes === 2) {
                throw new \RuntimeException('Synthetic interruption');
            }
        });
        $this->admin($url, [], 'publish')->assertStatus(500)->assertDontSee('Synthetic interruption');
        $this->assertSame(2, $writes);
        $this->assertSame(0, $this->class->rows('notices')->count());
        $this->assertSame(0, $this->class->rows('transactions')->count());
        $this->assertSame(3, $this->class->rows('human_revisions')->where('status', 'preview')->count());
        $this->assertNull($this->class->term()->published_at);
        $this->checkTotals();
        $this->admin($url, [], 'publish')->assertOk()->assertJsonPath('total', 90);
        $this->admin($url, [], 'publish')->assertOk()->assertJsonPath('total', 90);
        $this->assertSame(3, $this->class->rows('transactions')->count());
        $this->checkTotals();
    }

    public function test_db_constraints_and_private_code_storage(): void
    {
        $this->prepare();
        $code = $this->class->rows('activation_codes')->sole();
        $this->assertSame(32, strlen($code->code_digest));
        $this->assertTrue(hash_equals(hash_hmac('sha256', $this->codes[1], config('stars.activation'), true), $code->code_digest));
        $this->assertFalse(str_contains(serialize($this->class->rows('actions')->get()), $this->codes[1]));
        $this->assertFalse(str_contains(serialize($this->context()), $this->codes[1]));
        foreach (['is_active' => 2, 'class_id' => 999999] as $field => $invalid) {
            try {
                $this->class->rows('students')->where('id', $code->student_id)->update([$field => $invalid]);
                $this->fail("Constraint missing for $field");
            } catch (\Illuminate\Database\QueryException $e) {
                $this->assertContains((string) $e->getCode(), ['23000', 'HY000']);
            }
        }
        $this->assertSame(1, $this->class->activeStudents()->count());
    }
}
