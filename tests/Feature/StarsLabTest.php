<?php

namespace Tests\Feature;

use App\Jobs\StarsDelivery;
use App\Services\Stars\ClassAccess;
use App\Services\Stars\Lab\Environment;
use App\Services\Stars\Lab\Mirror;
use App\Services\Stars\Lab\NotificationSamples;
use App\Services\Stars\Release;
use App\Services\Stars\Scheduling\Message;
use App\Services\Stars\Scheduling\Outbox;
use App\Services\Stars\StarsClock;
use App\Services\Stars\TelegramClient;
use App\Services\Stars\TelegramWebhook;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Bootstrap\LoadConfiguration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\TestCase;

final class StarsLabTest extends TestCase
{
    private const ROOT = 'https://run.cherry.camp/stars-test/';

    public function createApplication(): Application
    {
        $app = require __DIR__.'/../../bootstrap/app.php';
        $app->afterBootstrapping(LoadConfiguration::class, function ($app) {
            $config = $app['config'];
            if ($config->get('database.default') !== 'sqlite' || $config->get('database.connections.sqlite.database') !== ':memory:'
                || $config->get('database.connections.sqlite.url')) {
                throw new \LogicException('Expected isolated SQLite.');
            }
            $config->set(['app.url' => 'https://run.cherry.camp', 'database.default' => 'mysql',
                'database.connections.mysql.url' => null, 'database.connections.mysql.database' => 'primary',
                'stars_lab' => ['enabled' => true, 'database' => 'sandbox_stars_test', 'username' => 'sandbox_user',
                    'password' => 'fake', 'chat' => 12345, 'pin' => 'example-12345', 'bot_username' => 'mock_testbot',
                    'token' => '123:fake', 'webhook' => str_repeat('w', 40), 'activation' => str_repeat('a', 40),
                    'key' => str_repeat('2', 64), 'outbound' => false]]);
        });
        Environment::bootstrap($app);
        $app->afterBootstrapping(LoadConfiguration::class, function ($app) {
            $config = $app['config'];
            self::assertSame('sandbox_stars_test', $config->get('database.connections.mysql.database'));
            self::assertSame('stars_test_session', $config->get('session.cookie'));
            self::assertSame('/stars-test', $config->get('session.path'));
            self::assertSame('stars_test', $config->get('stars.bot'));
            $config->set(['database.default' => 'sqlite', 'cache.default' => 'array', 'session.driver' => 'array',
                'stars.mirror_secret' => str_repeat('m', 64)]);
        });
        $app->make(Kernel::class)->bootstrap();

        return $app;
    }

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        $this->travelTo(CarbonImmutable::parse('2026-12-19 15:00', StarsClock::kyiv()));
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
        $this->artisan('migrate')->assertSuccessful();
    }

    private function scenario(string $op, array $data = [])
    {
        return $this->withSession(['admin_logged_in' => true])->postJson(self::ROOT.'admin/lab',
            ['scenario' => $op, 'action_key' => (string) Str::uuid()] + $data)->assertRedirect(self::ROOT.'admin/lab');
    }

    private function snapshot(string $operation, array $fields = [])
    {
        return $this->postJson(self::ROOT.'admin/lab/snapshots', ['operation' => $operation] + $fields);
    }

    public function test_future_wheel_can_be_rehearsed_then_drawn_on_the_lab_clock_and_restored(): void
    {
        $this->scenario('seed');
        $class = ClassAccess::current();
        $event = $class->rows('wheel_events')->sole()->id;
        $url = self::ROOT."admin/wheel/events/$event/";
        $key = fn () => ['action_key' => (string) Str::uuid()];
        $this->putJson($url.'exchange', $key() + [
            'version' => 1, 'name' => '21 грудня', 'ticket_price' => 30, 'status' => 'scheduled',
            'opens_at' => '2026-12-21T10:00', 'closes_at' => '2026-12-21T16:00', 'wheel_starts_at' => '2026-12-21T17:00',
        ])->assertOk();
        $this->putJson($url.'prizes', $key() + ['kind' => 'stars', 'stars_amount' => 50, 'quantity' => 10])->assertOk();
        $this->get(self::ROOT.'admin/wheel')->assertOk()->assertSee('в порядку купівлі')->assertSee('lab#clock');
        $this->snapshot('save', ['name' => 'До перевірки'])->assertRedirect();
        $saved = $class->rows('lab_snapshots')->sole();
        $path = self::ROOT."admin/wheel/rehearsal/$event";
        $this->postJson("$path/start", ['student_id' => $class->activeStudents()->min('id')])->assertRedirect();
        $run = ['run' => $this->get($path)->assertOk()->viewData('run')['id']];
        $this->get("$path/screen")->assertOk()->assertSee('Т-1')->assertDontSee('CherryCamp');
        $this->postJson("$path/spin", $run)->assertRedirect();
        $this->get("$path/screen")->assertOk()->assertSee('РЕПЕТИЦІЯ')->assertSee('50 ⭐')
            ->assertSee('wheel.css?v='.Release::VERSION)->assertSee('--spin-duration: 5s')->assertSee('spinDurationSeconds = 5;')
            ->assertDontSee('<audio', false)->assertDontSee('playAudio')->assertDontSee('.mp3');
        $this->postJson("$path/finish", $run)->assertRedirect();
        $this->assertSame(10, $class->rows('wheel_prizes')->sole()->remaining_qty);
        $this->assertSame(0, $class->rows('tickets')->count());

        $this->scenario('time', ['local' => '2026-12-21T11:00']);
        $this->scenario('tickets');
        $this->scenario('crowd');
        $this->scenario('time', ['local' => '2026-12-21T16:01']);
        $this->get(self::ROOT.'admin/wheel')->assertOk()->assertDontSee('в порядку купівлі');
        $this->postJson($url.'start', $key())->assertConflict();
        $this->scenario('time', ['local' => '2026-12-21T17:01']);
        $this->postJson($url.'start', $key())->assertOk();
        $queue = $class->rows('tickets')->orderBy('draw_order')->get();
        $this->assertCount(33, $queue);
        foreach ($queue->skip(1) as $i => $ticket) {
            $this->assertNotSame($queue[$i - 1]->student_id, $ticket->student_id);
        }
        $this->postJson($url.'spin', $key() + ['ticket_id' => $queue[0]->id])->assertOk();
        $this->assertSame(9, $class->rows('wheel_prizes')->sole()->remaining_qty);
        $this->snapshot('restore', ['snapshot_id' => $saved->id, 'confirmed' => 1])->assertRedirect();
        $this->assertSame('scheduled', $class->rows('exchanges')->sole()->status);
        $this->assertSame(0, $class->rows('tickets')->count());
        $this->assertSame(10, $class->rows('wheel_prizes')->sole()->remaining_qty);
        $this->scenario('real');
        Http::assertNothingSent();
    }

    public function test_restore_replays_the_same_tickets_and_stock_then_undo_recovers_the_finished_draw(): void
    {
        $this->scenario('seed');
        $class = ClassAccess::current();
        $this->scenario('grade');
        $this->scenario('adjust');
        $this->scenario('collector');
        $this->scenario('exchange');
        $this->scenario('tickets');
        $this->scenario('crowd');
        $this->travel(5)->seconds();
        $this->scenario('close');
        $event = $class->rows('wheel_events')->sole()->id;
        $url = self::ROOT."admin/wheel/events/$event/";
        $post = fn ($command, $data = []) => $this->postJson($url.$command, $data + ['action_key' => (string) Str::uuid()])->assertOk();
        $product = $this->postJson(self::ROOT.'admin/wheel/products', [
            'name' => 'Test Panda', 'quantity' => 3, 'value' => 2, 'action_key' => (string) Str::uuid(),
        ])->assertOk()->json('product_id');
        $this->putJson($url.'prizes', ['kind' => 'physical', 'quantity' => 2, 'product_id' => $product,
            'action_key' => (string) Str::uuid()])->assertOk();
        $class->rows('wheel_prizes')->where('kind', 'stars')->update(['remaining_qty' => 0]);
        $tickets = $class->rows('tickets')->orderBy('draw_order')->get()->all();
        $balance = fn () => $class->rows('students')->orderBy('id')->pluck('balance', 'id')->all();
        $before = $balance();
        $savedTime = StarsClock::now()->timestamp;
        $this->snapshot('save', ['name' => 'Перед запуском'])->assertRedirect();
        $saved = $class->rows('lab_snapshots')->sole();
        $this->assertSame(33, $saved->tickets);
        $this->assertSame(2, $saved->prizes);
        $this->get(self::ROOT.'admin/wheel')->assertOk()->assertSee('/stars-test/admin/lab#snapshots');
        $this->get(self::ROOT.'admin/lab')->assertOk()->assertSee('Перед запуском')->assertSee('Квитків 33');
        $restore = ['snapshot_id' => $saved->id, 'confirmed' => 1];
        $ticket = ['ticket_id' => $tickets[0]->id];
        $post('start');
        $spin = $post('spin', $ticket)->json('spin_id');
        $post('shown', $ticket);
        $this->postJson(self::ROOT."admin/wheel/spins/$spin/claim", ['action_key' => (string) Str::uuid()])->assertOk();
        $summary = $this->getJson($url.'preview')->assertOk()->assertJsonPath('count', 32)->json();
        $post('finish', $summary + ['confirmed' => 1]);
        $after = $balance();
        $this->assertNotSame($before, $after);
        $this->assertSame(2, $class->rows('products')->value('quantity'));
        $this->travel(3)->hours();
        $this->snapshot('restore', $restore)->assertRedirect();
        $this->assertSame($savedTime, StarsClock::now()->timestamp);
        $this->assertSame($before, $balance());
        $this->assertEquals($tickets, $class->rows('tickets')->orderBy('draw_order')->get()->all());
        $this->assertSame(3, $class->rows('products')->value('quantity'));
        $this->assertSame(2, $class->rows('product_allocations')->value('quantity'));
        $this->assertSame(0, $class->rows('spins')->count());
        $this->assertSame('planned', $class->rows('wheel_events')->value('status'));
        $undo = $class->rows('lab_snapshots')->where('automatic', true)->sole();
        $this->snapshot('restore', ['snapshot_id' => $undo->id, 'confirmed' => 1])->assertRedirect();
        $this->assertSame($after, $balance());
        $this->assertSame('finished', $class->rows('wheel_events')->value('status'));
        $this->assertNotNull($class->rows('spins')->sole()->claimed_at);
        $this->assertSame(1, $class->rows('product_allocations')->value('quantity'));
        $this->snapshot('restore', $restore)->assertRedirect();
        $post('start');
        $post('spin', $ticket)->assertJsonPath('result.label', 'Test Panda');
        $this->assertSame(2, $class->rows('lab_snapshots')->count());
        $this->snapshot('delete', $restore)->assertRedirect();
        $this->assertSame(1, $class->rows('spins')->count());
        $this->snapshot('restore', $restore)->assertNotFound();
        Http::assertNothingSent();
    }

    public function test_restore_rolls_back_the_entire_draw_and_undo_point_if_a_write_fails(): void
    {
        $this->scenario('seed');
        $this->scenario('exchange');
        $this->scenario('tickets');
        $class = ClassAccess::current();
        $this->snapshot('save', ['name' => 'Open'])->assertRedirect();
        $args = ['snapshot_id' => $class->rows('lab_snapshots')->value('id'), 'confirmed' => true];
        $this->scenario('plus');
        $this->snapshot('restore', $args)->assertRedirect();
        $undo = $class->rows('lab_snapshots')->where('automatic', true)->value('id');
        $this->travel(10)->seconds();
        $this->scenario('close');
        $tickets = $class->rows('tickets')->orderBy('id')->get()->all();
        $time = StarsClock::now()->timestamp;
        $fail = true;
        DB::listen(function ($query) use (&$fail) {
            if ($fail && str_starts_with($query->sql, 'insert into') && str_contains($query->sql, 'stars_tickets')) {
                $fail = false;
                throw new \RuntimeException('Interrupted test restore');
            }
        });
        $this->snapshot('restore', $args)->assertStatus(500);
        $this->assertFalse($fail);
        $this->assertSame($time, StarsClock::now()->timestamp);
        $this->assertSame($undo, $class->rows('lab_snapshots')->where('automatic', true)->value('id'));
        $this->assertEquals($tickets, $class->rows('tickets')->orderBy('id')->get()->all());
        $this->assertSame('closed', $class->rows('exchanges')->sole()->status);
        $this->snapshot('restore', $args)->assertRedirect();
        $this->assertSame('scheduled', $class->rows('exchanges')->sole()->status);
        $this->assertSame(1, $class->rows('semesters')->count());
    }

    public function test_snapshot_rejects_unconfirmed_and_damaged_restores_and_preserves_activation(): void
    {
        $this->snapshot('save', ['name' => 'X'])->assertRedirect(self::ROOT.'login');
        $this->scenario('seed');
        $class = ClassAccess::current();
        $this->snapshot('save', ['name' => ''])->assertUnprocessable();
        $this->snapshot('save', ['name' => 'First'])->assertRedirect();
        $id = $class->rows('lab_snapshots')->value('id');
        $args = ['snapshot_id' => $id, 'confirmed' => true];
        $this->snapshot('delete', ['snapshot_id' => $id])->assertUnprocessable();
        $this->snapshot('restore', ['snapshot_id' => $id])->assertUnprocessable();
        $student = $class->activeStudents()->min('id');
        $class->rows('students')->where('id', $student)->update(['telegram_id' => 12345, 'activated_at' => StarsClock::now()]);
        $this->scenario('plus');
        $class->rows('outbox')->update(['status' => 'sending']);
        $this->snapshot('restore', $args)->assertConflict();
        $class->rows('outbox')->update(['status' => 'ready']);
        $this->snapshot('save', ['name' => 'Queued'])->assertRedirect();
        $queued = $class->rows('lab_snapshots')->max('id');
        $this->snapshot('restore', $args)->assertRedirect();
        $this->assertSame(12345, $class->activeStudents()->find($student)->telegram_id);
        $this->assertSame(0, $class->rows('outbox')->count());
        $this->snapshot('restore', ['snapshot_id' => $queued, 'confirmed' => true])->assertRedirect();
        $this->assertSame('cancelled', $class->rows('outbox')->sole()->status);
        $class->rows('lab_snapshots')->where('id', $id)->update(['payload' => 'broken']);
        $this->snapshot('restore', $args)->assertConflict();
        $this->assertSame(10, $class->activeStudents()->find($student)->balance);
        config(['stars.lab' => false]);
        $this->snapshot('restore', $args)->assertNotFound();
        Http::assertNothingSent();
    }

    public function test_routes_seed_scenarios_game_and_wheel(): void
    {
        $this->get('https://run.cherry.camp/stars/app')->assertNotFound();
        $this->get(self::ROOT.'admin/lab')->assertRedirect(self::ROOT.'login');
        $this->get(self::ROOT.'login')->assertOk();
        $this->post(self::ROOT.'login', ['pin' => 'example-12345'])->assertRedirect(self::ROOT.'admin/lab');
        $this->get(self::ROOT.'admin/lab')->assertOk()->assertSee('Створити 30')->assertSee('data-stars-lab')
            ->assertSee('У робочий режим')->assertDontSee('lab#notifications');
        $this->scenario('seed')->assertSessionHas('activation');
        $class = ClassAccess::current();
        $this->assertSame(30, $class->activeStudents()->count());
        $this->get(self::ROOT.'app')->assertOk()->assertSee('/stars-test/mini/')->assertDontSee("fetch('/stars/mini/")
            ->assertSee('mini.css?v='.Release::VERSION)->assertSee('mini.js?v='.Release::VERSION)
            ->assertSee('wallet.js?v='.Release::VERSION);
        $lab = $this->get(self::ROOT.'admin/lab')->assertOk()->assertSee('Стів')->assertSee('Тестові інструменти')
            ->assertSee(Release::LABEL)->assertSee('admin.css?v='.Release::VERSION)
            ->assertSee('href="/stars/admin"', false);
        foreach (['snapshots', 'notifications', 'wheel', 'fireflies', 'clock', 'events'] as $anchor) {
            $lab->assertSee("lab#$anchor")->assertSee('id="'.$anchor.'"', false);
        }
        foreach (['plus', 'grade', 'adjust', 'award', 'collector'] as $op) {
            $this->scenario($op);
        }
        $this->assertGreaterThan(12, $class->rows('inventory')->count());
        $this->scenario('balance', ['balance' => -5]);
        $this->assertSame(-5, $class->activeStudents()->orderBy('id')->value('balance'));
        $this->scenario('game', ['mode' => 'combo', 'level' => 5, 'sequence' => '1234567', 'record' => 10, 'reset_reward' => 1]);
        $this->assertSame(10, $class->rows('firefly_records')->value('best_length'));
        $this->assertSame(2, $class->rows('game_weeks')->value('multiplier'));
        $this->assertSame('[1,2,3,4,5,6,7]', $class->rows('firefly_games')->where('status', 'playing')->value('sequence_json'));
        $this->scenario('game', ['mode' => 'paused', 'level' => 1, 'record' => 0]);
        $this->assertSame(0, $class->rows('firefly_records')->count());
        $this->scenario('exchange');
        $this->scenario('tickets');
        $this->scenario('crowd');
        $this->assertSame(33, $class->rows('tickets')->count());
        $this->travel(5)->seconds();
        $this->scenario('close');
        $this->get(self::ROOT.'admin/wheel')->assertOk()->assertSee('Почати розіграш')
            ->assertSee('href="/stars/admin/wheel"', false)->assertSee('lab#notifications')->assertSee('admin/wheel/rehearsal/');
        $this->scenario('time', ['local' => '2026-12-21T16:00']);
        $this->assertSame('16:00', StarsClock::now()->setTimezone(StarsClock::kyiv())->format('H:i'));
        $this->scenario('real');
        $this->assertSame(now()->timestamp, StarsClock::now()->timestamp);
    }

    public function test_mirror_is_minimal_authenticated_idempotent_and_recipient_limited(): void
    {
        $this->scenario('seed');
        $class = ClassAccess::current();
        $student = $class->activeStudents()->orderBy('id')->first();
        $class->rows('students')->where('id', $student->id)->update(['telegram_id' => 12345, 'activated_at' => StarsClock::now()]);
        $tx = (object) ['id' => 77, 'kind' => 'human', 'delta' => 15, 'detail_json' => json_encode([
            'base' => 10, 'progress' => 5, 'total' => 15, 'subjects' => [['title' => 'private', 'marks' => [11], 'progress_diff' => 5]],
            'student_id' => 77, 'telegram_id' => 44444, 'full_name' => 'secret'])];
        $data = Mirror::project($tx);
        $body = json_encode($data);
        foreach (['private', 'marks', 'student_id', 'telegram', 'secret'] as $field) {
            $this->assertStringNotContainsString($field, $body);
        }
        $url = self::ROOT.'lab/mirror';
        $this->postJson($url, $data)->assertForbidden();
        $time = (string) time();
        $headers = ['X-Stars-Time' => $time, 'X-Stars-Signature' => hash_hmac('sha256', $time.'.'.$body, config('stars.mirror_secret'))];
        $this->postJson($url, ['delta' => 99] + $data, $headers)->assertForbidden();
        for ($i = 0; $i < 2; $i++) {
            $this->postJson($url, $data, $headers)->assertOk()->assertJsonPath('accepted', true);
        }
        $this->assertSame(15, $class->activeStudents()->find($student->id)->balance);
        $this->assertSame(1, $class->rows('transactions')->count());
        $box = $class->rows('outbox')->sole();
        $message = Message::build($class, $class->activeStudents()->find($student->id), $box);
        $this->assertStringContainsString(self::ROOT.'app', json_encode($message, JSON_UNESCAPED_SLASHES));
        $this->assertSame('failed', app(TelegramClient::class)->deliver(['chat_id' => 777])['status']);
        $this->postJson(self::ROOT.'bot/stars_test/webhook', ['update_id' => 12, 'message' => [
            'from' => ['id' => 555], 'chat' => ['type' => 'private', 'id' => 555], 'text' => '/start']],
            ['X-Telegram-Bot-Api-Secret-Token' => config('stars.webhook')])->assertOk();
        $this->assertSame(0, $class->rows('bot_updates')->count());
        Http::assertNothingSent();
    }

    public function test_release_label_only_in_test_bot_replies(): void
    {
        Http::fake(['https://api.telegram.org/bot123:fake/*' => Http::response(['ok' => true, 'result' => ['message_id' => 1]])]);
        config(['stars.outbound' => true]);
        $client = app(TelegramClient::class);
        $class = ClassAccess::current();
        $client->reply(12345, [$class, null, 'start']);
        $label = Release::LABEL;
        Http::assertSent(fn ($r) => str_ends_with($r->url(), '/sendMessage') && str_contains($r['text'], $label));
        config(['stars.lab' => false]);
        $client->reply(12345, [$class, null, 'start']);
        $this->assertSame(TelegramClient::PIN, Http::recorded()->last()[0]['text']);
    }

    public function test_all_message_samples_go_to_owner_at_night_without_writes_or_queueing(): void
    {
        Queue::fake();
        Http::fake(['https://api.telegram.org/bot123:fake/*' => Http::response(['ok' => true, 'result' => ['message_id' => 90]])]);
        $this->scenario('seed');
        $this->scenario('time', ['local' => '2026-12-19T23:20']);
        $class = ClassAccess::current();
        $class->rows('students')->where('id', $class->activeStudents()->min('id'))->update([
            'telegram_id' => 12345, 'activated_at' => StarsClock::now(),
        ]);
        $this->scenario('plus');
        $this->assertSame('digest', $class->rows('outbox')->sole()->kind);
        $time = StarsClock::now();
        config(['stars.outbound' => true]);
        $writes = [];
        DB::listen(function ($query) use (&$writes) {
            if (! preg_match('/^\s*select\b/i', $query->sql)) {
                $writes[] = $query->sql;
            }
        });
        $path = self::ROOT.'admin/lab/messages';
        $this->get(self::ROOT.'admin/lab')->assertOk()->assertSee($path);
        $page = $this->get($path)->assertOk()->assertSee('Приклади сповіщень')->assertSee('data:image/png;base64,')
            ->assertDontSee('123:fake')->assertDontSee('Secret Name');
        Http::assertNothingSent();
        $samples = array_merge(...array_values(NotificationSamples::groups()));
        $this->assertCount(22, $samples);
        foreach ($samples as $key => [$title, $body]) {
            $page->assertSee($path.'/'.$key)->assertSee($title);
            $this->postJson($path.'/'.$key, ['chat_id' => 999, 'text' => 'injected', 'url' => 'https://invalid.example'])
                ->assertOk()->assertJsonPath('sent', true);
            $request = Http::recorded()->last()[0];
            if ($key === 'welcome') {
                $this->assertStringEndsWith('/sendPhoto', $request->url());
                $this->assertTrue($request->hasFile('photo', file_get_contents(resource_path('stars_bot_welcome.png')), 'stars_bot_welcome.png'));
                $fields = array_column($request->data(), 'contents', 'name');
                $this->assertSame(TelegramClient::WELCOME, $fields['caption']);
            } else {
                $this->assertStringEndsWith('/sendMessage', $request->url());
                $fields = $request->data();
                $this->assertSame($body['text'], $fields['text']);
                $this->assertStringNotContainsString('injected', $fields['text']);
                if (isset($fields['reply_markup']['inline_keyboard'])) {
                    $this->assertSame(self::ROOT.'sample', $fields['reply_markup']['inline_keyboard'][0][0]['web_app']['url']);
                }
            }
            $this->assertSame('HTML', $fields['parse_mode']);
            $this->assertSame('12345', (string) $fields['chat_id']);
        }
        $this->get(self::ROOT.'sample')->assertOk()->assertSee('Кнопка працює')->assertDontSee('mini/session');
        Http::assertSentCount(22);
        Queue::assertNothingPushed();
        $this->assertSame([], $writes);
        $this->assertTrue($time->equalTo(StarsClock::now()));
        $this->assertNull(Outbox::testDeliveryUntil());
    }

    public function test_message_samples_require_lab_login_valid_template_and_enabled_delivery(): void
    {
        $path = self::ROOT.'admin/lab/messages';
        $this->get($path)->assertRedirect(self::ROOT.'login');
        $this->post($path.'/pin')->assertRedirect(self::ROOT.'login');
        $this->withSession(['admin_logged_in' => true]);
        $this->get($path)->assertOk()->assertSee('Надсилання недоступне');
        $this->postJson($path.'/pin')->assertStatus(503)->assertJsonPath('sent', false);
        config(['stars.outbound' => true]);
        $this->postJson($path.'/all')->assertNotFound();
        $this->postJson($path.'/pin', [], ['Authorization' => 'Bearer student'])->assertForbidden();
        config(['stars.lab_chat' => 0]);
        $this->postJson($path.'/credit')->assertStatus(503);
        Http::assertNothingSent();
        config(['stars.lab_chat' => 12345]);
        Http::fake(['https://api.telegram.org/bot123:fake/sendMessage' => Http::sequence()
            ->push(['ok' => false, 'error_code' => 429, 'parameters' => ['retry_after' => 12]], 429)
            ->push(['ok' => true, 'result' => []])
            ->push(['ok' => true, 'result' => ['message_id' => 1]])]);
        $this->postJson($path.'/pin')->assertStatus(503)->assertJsonPath('sent', false)->assertSee('12');
        $this->postJson($path.'/pin')->assertStatus(503)->assertJsonPath('sent', false);
        $this->post($path.'/pin')->assertRedirect($path.'#sample-pin')->assertSessionHas('sampleResult.sent', true);
        Http::assertSentCount(3);
    }

    public function test_night_delivery_window_is_temporary_and_only_for_the_lab_owner(): void
    {
        Http::fake(['https://api.telegram.org/bot123:fake/sendMessage' => Http::response(['ok' => true, 'result' => ['message_id' => 7]])]);
        Queue::fake();
        $this->scenario('seed');
        $this->scenario('time', ['local' => '2026-12-19T23:10']);
        $class = ClassAccess::current();
        $student = $class->activeStudents()->orderBy('id')->first();
        config(['stars.outbound' => true]);
        $this->scenario('delivery_on')->assertSessionHasErrors();
        $this->assertNull(Outbox::testDeliveryUntil());
        $class->rows('students')->where('id', $student->id)->update(['telegram_id' => 12345, 'activated_at' => StarsClock::now()]);
        $this->scenario('plus');
        $digest = $class->rows('outbox')->where('kind', 'digest')->sole();
        $this->scenario('delivery_on');
        $this->assertSame(now()->timestamp + 900, Outbox::testDeliveryUntil()->timestamp);
        $this->get(self::ROOT.'admin/lab')->assertOk()->assertSee('Повернути тихі години');
        $this->scenario('grade');
        $this->scenario('balance', ['balance' => 90]);
        $this->scenario('exchange');
        $this->scenario('remind');
        $this->assertSame(1, $class->rows('outbox')->where('kind', 'remind')->count());
        foreach ($class->rows('outbox')->get() as $box) {
            (new StarsDelivery($box->id))->handle(app(TelegramClient::class));
        }
        Http::assertSentCount(3);
        foreach (Http::recorded() as [$req]) {
            $this->assertSame(12345, $req['chat_id']);
            $this->assertSame('HTML', $req['parse_mode']);
            $this->assertStringStartsWith(self::ROOT.'app', $req['reply_markup']['inline_keyboard'][0][0]['web_app']['url']);
        }
        Http::assertSent(fn ($r) => str_contains($r['text'], 'Доступно квитків · <b>3</b>'));
        $this->assertSame('ready', $class->rows('outbox')->find($digest->id)->status);
        $this->scenario('delivery_off');
        $this->assertNull(Outbox::testDeliveryUntil());
        $this->scenario('delivery_on');
        $this->scenario('time', ['local' => '2026-12-20T03:30']);
        $local = StarsClock::now()->setTimezone(StarsClock::kyiv());
        $this->assertFalse(Outbox::quiet($local));
        config(['stars.lab' => false]);
        $this->assertTrue(Outbox::quiet($local));
        config(['stars.lab' => true]);
        $this->travel(15)->minutes();
        $this->assertTrue(Outbox::quiet($local));
        $this->scenario('plus');
        $this->assertSame(2, $class->rows('notices')->where('outbox_id', $digest->id)->count());
    }

    public function test_test_bot_and_reminder_use_only_test_routes(): void
    {
        $this->scenario('seed');
        $code = session('activation');
        config(['stars.outbound' => true]);
        Http::fake(['https://api.telegram.org/bot123:fake/*' => Http::response(['ok' => true, 'result' => ['message_id' => 1]])]);
        $this->postJson(self::ROOT.'bot/7g/webhook', [], ['X-Telegram-Bot-Api-Secret-Token' => config('stars.webhook')])->assertNotFound();
        $this->postJson(self::ROOT.'bot/stars_test/webhook', ['update_id' => 1, 'message' => [
            'from' => ['id' => 12345], 'chat' => ['type' => 'private', 'id' => 12345], 'text' => $code]],
            ['X-Telegram-Bot-Api-Secret-Token' => config('stars.webhook')])->assertOk();
        Http::assertSent(fn ($request) => $request['chat_id'] === 12345 && ($request['menu_button']['web_app']['url'] ?? null) === self::ROOT.'app');
        $this->scenario('balance', ['balance' => 100]);
        $this->scenario('exchange');
        $this->scenario('remind');
        $this->assertSame(1, ClassAccess::current()->rows('notices')->where('kind', 'remind')->whereNotNull('outbox_id')->count());
    }

    public function test_setup_can_identify_owner_from_new_bot_challenge(): void
    {
        $challenge = null;
        config(['stars.lab_chat' => 0]);
        Http::fake(function ($request) use (&$challenge) {
            $result = match (basename($request->url())) {
                'getMe' => ['is_bot' => true, 'username' => 'mock_testbot'],
                'getWebhookInfo' => ['url' => '', 'pending_update_count' => 0],
                'getUpdates' => isset($request['offset']) ? [] : [['update_id' => 101,
                    'message' => ['from' => ['id' => 777], 'chat' => ['type' => 'private', 'id' => 777], 'text' => $challenge]]],
            };

            return Http::response(['ok' => true, 'result' => $result]);
        });
        $id = app(TelegramWebhook::class)->identifyTester(function ($name, $text) use (&$challenge) {
            $challenge = $text;

            return true;
        });
        $this->assertSame(777, $id);
        Http::assertSentCount(4);
    }

    public function test_export_retains_cursor_after_failed_delivery(): void
    {
        $this->scenario('seed');
        $dir = sys_get_temp_dir().'/stars-lab-'.Str::uuid();
        mkdir($dir.'/app', 0700, true);
        $storage = storage_path();
        $this->app->useStoragePath($dir);
        $this->app['env'] = 'production';
        config(['stars.lab' => false, 'stars.mirror_student' => ClassAccess::current()->activeStudents()->min('id')]);
        $mirror = app(Mirror::class);
        Http::fake([self::ROOT.'lab/mirror' => Http::sequence()->push([], 503)->push(['accepted' => true])]);
        try {
            $this->assertSame(0, $mirror->send(true));
            $this->app['env'] = 'testing';
            config(['stars.lab' => true]);
            $this->scenario('grade');
            $this->app['env'] = 'production';
            config(['stars.lab' => false]);
            try {
                $mirror->send(false);
                $this->fail('Expected failed delivery.');
            } catch (\RuntimeException $e) {
                $this->assertStringContainsString('Cursor retained', $e->getMessage());
            }
            $this->assertSame(1, $mirror->send(false));
            $this->assertSame(0, $mirror->send(false));
            Http::assertSentCount(2);
            $this->assertSame(Http::recorded()[0][0]->body(), Http::recorded()[1][0]->body());
        } finally {
            $this->app->useStoragePath($storage);
            if (is_file($dir.'/app/stars-mirror.json')) {
                unlink($dir.'/app/stars-mirror.json');
            }
            rmdir($dir.'/app');
            rmdir($dir);
        }
    }
}
