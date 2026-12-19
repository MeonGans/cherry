<?php

namespace Tests\Feature;

use App\Services\Stars\ClassAccess;
use App\Services\Stars\Lab\Environment;
use App\Services\Stars\Lab\Mirror;
use App\Services\Stars\Scheduling\Message;
use App\Services\Stars\StarsClock;
use App\Services\Stars\TelegramClient;
use App\Services\Stars\TelegramWebhook;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Bootstrap\LoadConfiguration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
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

    public function test_routes_seed_scenarios_game_and_wheel(): void
    {
        $this->get('https://run.cherry.camp/stars/app')->assertNotFound();
        $this->get(self::ROOT.'admin/lab')->assertRedirect(self::ROOT.'login');
        $this->get(self::ROOT.'login')->assertOk();
        $this->post(self::ROOT.'login', ['pin' => 'example-12345'])->assertRedirect(self::ROOT.'admin/lab');
        $this->get(self::ROOT.'admin/lab')->assertOk()->assertSee('Створити 30');
        $this->scenario('seed')->assertSessionHas('activation');
        $class = ClassAccess::current();
        $this->assertSame(30, $class->activeStudents()->count());
        $this->get(self::ROOT.'app')->assertOk()->assertSee('/stars-test/mini/')->assertDontSee("fetch('/stars/mini/");
        $this->get(self::ROOT.'admin/lab')->assertOk()->assertSee('Стів');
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
        $this->get(self::ROOT.'admin/wheel')->assertOk()->assertSee('Почати розіграш');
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
