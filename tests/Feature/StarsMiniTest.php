<?php

namespace Tests\Feature;

use App\Jobs\StarsDelivery;
use App\Services\Stars\ClassAccess;
use App\Services\Stars\Progress;
use App\Services\Stars\Scheduling\Message;
use App\Services\Stars\Scheduling\StarsTick;
use App\Services\Stars\StarsClock;
use App\Services\Stars\TelegramClient;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\StarsWheelFixture;
use Tests\TestCase;

final class StarsMiniTest extends TestCase
{
    private const ROOT = 'https://localhost/stars/';

    private $class;

    private $id;

    private $token;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        config(['stars.enabled' => true, 'stars.students' => true, 'stars.outbound' => false, 'stars.bot' => '7g', 'stars.teacher' => 1,
            'stars.token' => 'synthetic', 'app.url' => 'https://localhost']);
        $this->at('20 12:00');
        if (getenv('STARS_TEST_MYSQL') === '1' && ! str_contains($this->name(), 'delivery')) {
            StarsWheelFixture::mysql();
            DB::beginTransaction();
        } else {
            $this->assertSame(':memory:', DB::connection()->getDatabaseName());
            $this->artisan('migrate')->assertSuccessful();
        }
        $this->class = ClassAccess::current();
        $this->rows('human_terms')->update(['published_at' => now('UTC')]);
        [$this->id,$this->token] = StarsWheelFixture::student($this->class, 1);
    }

    protected function tearDown(): void
    {
        if ($this->app && DB::transactionLevel()) {
            DB::rollBack();
        }
        parent::tearDown();
    }

    private function at(string $time): void
    {
        $this->travelTo(CarbonImmutable::parse("2026-12-$time", StarsClock::kyiv()));
    }

    private function rows(string $name)
    {
        return $this->class->rows($name);
    }

    private function admin(string $path, array $body)
    {
        return $this->withSession(['admin_logged_in' => true])->postJson(self::ROOT.'admin/'.$path, $body, ['Idempotency-Key' => (string) Str::uuid()]);
    }

    private function mini(string $path, ?array $body = null, ?string $key = null)
    {
        return $this->json(is_null($body) ? 'GET' : 'POST', self::ROOT.'mini/'.$path, $body ?? [],
            ['Authorization' => 'Bearer '.$this->token, 'Idempotency-Key' => $key ?? (string) Str::uuid()]);
    }

    private function grant(int $amount): void
    {
        $this->admin('ledger/grants', ['students' => [$this->id], 'amount' => $amount, 'note' => 'Private note', 'confirmed' => 1])->assertOk();
    }

    private function tick(): void
    {
        app(StarsTick::class)->run();
    }

    private function deliver(int $id): void
    {
        config(['stars.outbound' => true]);
        (new StarsDelivery($id))->handle(app(TelegramClient::class));
        config(['stars.outbound' => false]);
    }

    public function test_catalog_checkout_repurchase_and_exact_refunds(): void
    {
        $this->assertSame(43, $this->rows('items')->count());
        $this->assertSame(560, (int) $this->rows('items')->sum('base_price'));
        foreach ($this->rows('items')->get() as $item) {
            $this->assertFileExists(public_path($item->asset_path));
        }
        $frame = $this->rows('items')->where('sku', 'forest/frame/1')->value('id');
        $avatar = $this->rows('items')->where('sku', 'orbit/avatar/0')->value('id');
        $wheel = $this->rows('items')->where('channel', 'wheel')->value('id');
        $manual = ['item_id' => $frame, 'percent' => 30, 'start' => '2026-12-20T11:00', 'end' => '2026-12-20T13:00'];
        $this->admin('shop/discounts', ['item_id' => $wheel] + $manual)->assertStatus(422);
        $this->admin('shop/discounts', $manual)->assertOk();
        $this->admin('shop/discounts', $manual)->assertConflict();
        $this->admin('shop/discounts', ['start' => '2026-12-20T13:00', 'end' => '2026-12-20T17:00', 'percent' => 20] + $manual)->assertOk();
        $this->grant(85);
        $this->get(self::ROOT.'admin/shop')->assertOk()->assertSee('Світлячки');
        $this->get(self::ROOT.'app')->assertOk()->assertSee('Битва за рифи');
        $profile = $this->mini('profile')->assertOk()->assertJsonCount(40, 'items')->json();
        $old = array_column($profile['items'], null, 'item_id');
        $this->assertSame(10, $old[$frame]['paid_price']);
        $this->assertArrayNotHasKey($wheel, $old);
        $this->at('20 13:00');
        $profile = $this->mini('profile')->assertOk()->json();
        $this->assertSame(12, $this->rows('inventory')->count());
        $items = array_column($profile['items'], null, 'item_id');
        $pick = fn ($i) => array_intersect_key($i, ['item_id' => 1, 'quote' => 1]);
        $basket = ['items' => [$pick($items[$avatar]), $pick($items[$frame])], 'total' => 32, 'balance' => 85];
        $this->mini('shop', ['total' => 31] + $basket)->assertConflict();
        $this->mini('shop', ['items' => [$pick($items[$avatar]), $pick($old[$frame])]] + $basket)->assertConflict();
        $this->mini('shop', ['items' => [['item_id' => $wheel, 'quote' => str_repeat('a', 64)]]] + $basket)->assertConflict();
        $this->assertSame(0, $this->rows('order_lines')->count());
        $order = $this->mini('shop', $basket, 'buy')->assertOk()->assertJsonPath('balance', 53)->json('transaction_id');
        $this->mini('shop', $basket, 'buy')->assertOk()->assertJsonPath('transaction_id', $order);
        $this->mini('shop', ['balance' => 53] + $basket)->assertConflict();
        $this->assertSame(2, $this->rows('order_lines')->count());
        $this->assertSame(1, $this->rows('profile_changes')->count());
        $slots = ['frame' => $frame, 'avatar' => $avatar, 'background' => $this->rows('items')->where('sku', 'starter/background/2')->value('id')];
        $save = $slots + ['version' => $profile['version']];
        $this->mini('profile', ['avatar' => $frame] + $save)->assertConflict();
        $this->mini('profile', $save)->assertOk();
        $this->assertNotNull(Progress::preview($this->class, $this->id)[18]['first_met_at']);
        $this->admin("shop/prices/$frame", ['version' => 1, 'price' => 19])->assertOk();
        $this->artisan('stars:catalog')->assertSuccessful();
        $this->assertSame(19, $this->rows('items')->find($frame)->base_price);
        $refund = ['lines' => [$this->rows('order_lines')->where('item_id', $frame)->value('id')], 'total' => 12, 'confirmed' => 1];
        $path = "shop/orders/$order/refund";
        $this->admin($path, ['total' => 19] + $refund)->assertConflict();
        $this->admin($path, $refund)->assertOk();
        $this->admin($path, $refund)->assertConflict();
        $after = $this->mini('profile')->assertOk()->assertJsonPath('balance', 65)->assertJsonPath('earned', 85)->json();
        $this->assertEquals(['frame' => $profile['slots']['frame']] + $slots, $after['slots']);
        $this->assertSame(85, (int) $this->rows('transactions')->sum('limit_delta'));
        $new = array_column($after['items'], null, 'item_id')[$frame];
        $buy = $this->mini('shop', ['items' => [$pick($new)], 'balance' => 65, 'total' => 15])->assertOk()->json('transaction_id');
        $this->admin($path, $refund)->assertConflict();
        $this->assertNull($this->rows('inventory')->where('item_id', $frame)->sole()->revoked_at);
        $this->admin("shop/orders/$buy/refund", ['total' => 15, 'confirmed' => true, 'lines' => [$this->rows('order_lines')->where('transaction_id', $buy)->value('id')]])->assertOk();
        $this->assertSame(65, $this->rows('students')->value('balance'));
        Http::assertNothingSent();
    }

    private function round(int $length): array
    {
        $g = $this->mini('fireflies', [])->assertOk()->json();
        $this->mini('fireflies', [])->assertExactJson($g);
        for ($n = 3; $n <= $length; $n++) {
            $this->assertCount($n, $g['sequence']);
            $body = ['level' => $g['level'], 'version' => $g['version'], 'positions' => $g['sequence']];
            $path = "fireflies/{$g['game']}/answer";
            $key = (string) Str::uuid();
            $g = $this->mini($path, $body, $key)->assertOk()->json();
            $this->mini($path, $body, $key)->assertExactJson($g);
            $this->mini($path, $body)->assertConflict();
        }

        return $g;
    }

    private function mistake(array $g)
    {
        return $this->mini("fireflies/{$g['game']}/answer", ['level' => $g['level'], 'version' => $g['version'], 'positions' => [$g['sequence'][0] % 9 + 1]]);
    }

    public function test_records_boundary_combo_and_late_answer(): void
    {
        $combo = ['week_start' => '2026-12-21', 'multiplier' => 2, 'game_mode' => 'active', 'announce' => 1];
        $this->admin('shop/weeks', $combo)->assertOk();
        foreach ([4, 5, 5, 6, 7] as $length) {
            $g = $this->round($length);
            $this->mistake($g)->assertOk()->assertJsonPath('score', $length)->assertJsonPath('mistake', 1);
        }
        $this->assertSame(3, $this->rows('firefly_records')->sole()->improvements);
        $this->assertSame(3, Progress::preview($this->class, $this->id)[23]['current_value']);
        $this->assertNotNull($this->rows('achievement_progress')->where('badge_no', 23)->value('first_met_at'));
        $this->at('20 23:59:59');
        $g = $this->round(7);
        $this->assertSame(0, $g['points']);
        $this->assertSame(1, $this->rows('firefly_rewards')->sole()->points);
        foreach (['21 00:00:00', '21 00:14:59'] as $when) {
            $this->at($when);
            $this->tick();
            $this->get(self::ROOT.'app?spin_id=1')->assertStatus(503);
            foreach (['me', 'history', 'tickets', 'profile'] as $path) {
                $this->mini($path)->assertStatus(503);
            }
            foreach (['session', 'shop', 'profile', 'notifications', 'notices/1/seen', 'exchanges/1/tickets', 'fireflies', 'fireflies/1/answer', 'fireflies/1/exit'] as $path) {
                $this->mini($path, [])->assertStatus(503);
            }
            $this->get(self::ROOT.'admin/shop')->assertOk();
            $this->get('https://localhost/')->assertStatus(200);
        }
        $this->assertSame('expired', $this->rows('firefly_games')->find($g['game'])->status);
        $this->at('21 00:15:00');
        $this->mistake($g)->assertConflict();
        $this->admin('shop/weeks', $combo)->assertStatus(422);
        $this->mini('profile')->assertOk()->assertJsonPath('game.limit', 2)->assertJsonPath('game.earned', 0)->assertJsonPath('game.record', 7);
        $this->rows('exchanges')->update(['status' => 'scheduled']);
        $next = $this->round(7);
        $this->assertSame(2, $next['points']);
        $this->at('21 16:00');
        $this->tick();
        $this->tick();
        $this->assertSame(2, $this->rows('semesters')->count());
        $this->mini('fireflies', [])->assertExactJson(array_diff_key($next, ['points' => 1]));
        $this->mistake($next)->assertOk();
        $this->assertSame(0, $this->round(7)['points']);
        $this->assertSame(3, $this->rows('students')->value('balance'));
        $this->assertSame(2, $this->rows('firefly_rewards')->count());
        $this->assertSame(1, $this->rows('notices')->where('kind', 'combo')->count());
    }

    public function test_catchup_without_tick_practice_pause_and_exit(): void
    {
        $week = ['week_start' => '2026-12-21', 'multiplier' => 1, 'game_mode' => 'practice'];
        $this->admin('shop/weeks', $week)->assertOk();
        $this->admin('shop/weeks', ['week_start' => '2026-12-28', 'game_mode' => 'paused'] + $week)->assertOk();
        $this->at('20 23:59:59');
        $six = $this->round(7);
        $this->assertSame(1, $six['points']);
        $this->at('21 00:00');
        $this->mistake($six)->assertStatus(503);
        $this->assertSame('expired', $this->rows('firefly_games')->sole()->status);
        $this->assertSame(1, $this->rows('students')->value('balance'));
        $this->assertSame(0, $this->rows('firefly_records')->count());
        $this->at('21 00:15');
        $practice = $this->round(7);
        $this->assertSame(0, $practice['points']);
        $this->mini("fireflies/{$practice['game']}/exit", ['version' => 6, 'level' => 6])->assertOk();
        $this->assertSame('abandoned', $this->rows('firefly_games')->find($practice['game'])->status);
        $this->mistake($this->round(4))->assertJsonPath('record', 4);
        $this->assertSame(1, $this->rows('firefly_records')->sole()->games_completed);
        $this->at('28 00:15');
        $this->mini('fireflies', [])->assertConflict();
        $this->assertSame(1, $this->rows('firefly_rewards')->count());
        $this->assertSame(3, $this->rows('discounts')->count());
        $this->tick();
        $this->assertSame(3, $this->rows('discounts')->count());
    }

    public function test_season_stale_quotes_and_owner_isolation(): void
    {
        $this->grant(80);
        $item = $this->rows('items')->where('sku', 'orbit/avatar/0')->first();
        $this->rows('collections')->where('id', $item->collection_id)->update(['kind' => 'seasonal', 'ends_at' => '2026-12-20 11:00:00']);
        $get = fn () => collect($this->mini('profile')->assertOk()->json('items'))->firstWhere('item_id', $item->id);
        $cart = fn ($offer) => ['balance' => 80, 'total' => $offer['paid_price'], 'items' => [['item_id' => $item->id, 'quote' => $offer['quote']]]];
        $old = $cart($get());
        $this->admin("shop/prices/$item->id", ['price' => 21, 'version' => 1])->assertOk();
        $this->mini('shop', $old)->assertConflict();
        $this->mini('shop', $cart($get()))->assertOk();
        $this->at('20 13:00');
        $mine = $get();
        $this->assertTrue($mine['owned']);
        $this->assertFalse($mine['selling']);
        $g = $this->round(3);
        [$id,$this->token] = StarsWheelFixture::student($this->class, 2);
        $this->mistake($g)->assertConflict();
        $this->assertNull($get());
        $this->mini('profile?student_id='.$this->id)->assertNotFound();
        $this->assertSame(0, $this->rows('students')->find($id)->balance);
    }

    public function test_delivery_after_commit_retry_unknown_and_worker_probe(): void
    {
        Http::fakeSequence()->push(['ok' => false, 'error_code' => 429, 'parameters' => ['retry_after' => 12]], 429)
            ->push(['ok' => true, 'result' => ['message_id' => 123]])->push('lost', 502)->push(['ok' => false], 403);
        config(['stars.outbound' => true]);
        DB::beginTransaction();
        $this->grant(6);
        $this->assertSame(0, DB::table('queue_stars_jobs')->count());
        DB::rollBack();
        $this->assertSame(0, $this->rows('outbox')->count());
        DB::beginTransaction();
        $this->grant(6);
        $id = $this->rows('outbox')->sole()->id;
        $this->deliver($id);
        config(['stars.outbound' => true]);
        Http::assertNothingSent();
        $this->assertSame(0, DB::table('queue_stars_jobs')->count());
        DB::commit();
        $this->assertSame(1, DB::table('queue_stars_jobs')->count());
        $this->tick();
        $this->tick();
        $this->assertSame(1, DB::table('queue_stars_jobs')->count());
        $this->deliver($id);
        $this->assertSame('ready', $this->rows('outbox')->find($id)->status);
        $this->deliver($id);
        Http::assertSentCount(1);
        $this->at('20 12:00:12');
        $this->deliver($id);
        $this->deliver($id);
        $this->assertSame(123, $this->rows('outbox')->find($id)->telegram_message_id);
        foreach (['unknown', 'failed'] as $status) {
            $this->grant(2);
            $last = $this->rows('outbox')->latest('id')->value('id');
            $this->deliver($last);
            $this->deliver($last);
            $this->assertSame($status, $this->rows('outbox')->find($last)->status);
        }
        $this->grant(3);
        $this->rows('outbox')->where('status', 'ready')->update(['status' => 'sending', 'lease_until' => now('UTC')]);
        $this->tick();
        $this->assertSame(2, $this->rows('outbox')->where('status', 'unknown')->count());
        Http::assertSentCount(4);
        $this->artisan('stars:probe')->assertSuccessful();
        $this->artisan('queue:work', ['connection' => 'stars', '--queue' => 'stars', '--stop-when-empty' => true, '--sleep' => 0])->assertSuccessful();
        $this->assertTrue(Str::isUuid(Cache::get('stars.probe')['id']));
        $this->artisan('stars:status')->assertSuccessful();
        $this->assertSame(13, $this->rows('students')->value('balance'));
    }

    public function test_delivery_cards_escape_labels_preserve_links_and_fit_long_digests(): void
    {
        $this->grant(10);
        $box = $this->rows('outbox')->sole();
        $notice = $this->rows('notices')->sole();
        $student = $this->rows('students')->sole();
        $build = function (string $kind, array $fields, bool $seen = false) use ($student, $box) {
            $this->rows('notices')->update(['kind' => $kind, 'data_json' => json_encode($fields),
                'seen_at' => $seen ? now('UTC') : null]);

            return Message::build($this->class, $student, $box);
        };
        $url = fn ($message) => $message['reply_markup']['inline_keyboard'][0][0]['web_app']['url'];
        $prize = ['label' => 'A & B <b>💫</b>', 'spin_id' => 8];
        $win = $build('wheel_claim', $prize);
        $this->assertSame('HTML', $win['parse_mode']);
        $this->assertStringContainsString('A &amp; B &lt;b&gt;💫&lt;/b&gt;', $win['text']);
        $this->assertSame(self::ROOT.'app?spin_id=8', $url($win));
        $this->assertNull($build('wheel_claim', $prize, true));
        $earned = $build('award', ['label' => 'Hidden', 'delta' => 3], true);
        $this->assertStringNotContainsString('Hidden', $earned['text']);
        $this->assertStringContainsString('+3 ⭐', $earned['text']);
        $this->assertNull($build('combo', ['day' => '2026-12-19']));
        $combo = $build('combo', ['day' => '2026-12-20']);
        $this->assertSame(self::ROOT.'app?tab=games', $url($combo));
        $this->assertStringContainsString('2 ⭐', $combo['text']);
        $tx = $this->rows('transactions')->sole()->id;
        foreach (['ticket_void' => 'скасовано', 'ticket_return' => 'невикористані', 'shop_return' => 'магазині'] as $kind => $word) {
            $refund = $build($kind, ['delta' => 30] + ($kind === 'ticket_return' ? [] : ['transaction_id' => $tx]));
            $this->assertStringContainsString('+30 ⭐', $refund['text']);
            $this->assertStringContainsString($word, $refund['text']);
            $this->assertStringEndsWith($kind === 'ticket_return' ? '?tab=tickets' : '?transaction_id='.$tx, $url($refund));
        }
        $box->kind = 'digest';
        for ($i = 0; $i < 14; $i++) {
            $this->rows('notices')->insert($this->class->fields() + ['student_id' => $student->id, 'outbox_id' => $box->id,
                'action_id' => $notice->action_id, 'notice_key' => random_bytes(32), 'kind' => 'award',
                'visible_at' => now('UTC'), 'data_json' => '{}']);
        }
        $long = $build('award', ['label' => str_repeat('&<', 100)]);
        $this->assertStringEndsWith('Інші події переглянь у кабінеті.', $long['text']);
        $this->assertLessThanOrEqual(4096, mb_strlen($long['text']));
        $this->assertSame(substr_count($long['text'], '<b>'), substr_count($long['text'], '</b>'));
        $this->assertStringNotContainsString('+0', $long['text']);
        $this->assertSame(self::ROOT.'app', $url($long));
    }

    public function test_delivery_quiet_digest_seen_award_and_disabled_preferences(): void
    {
        Http::fake(['*' => Http::response(['ok' => true, 'result' => ['message_id' => 12]])]);
        $this->at('20 21:59:59');
        $this->grant(1);
        $this->deliver($this->rows('outbox')->sole()->id);
        $this->at('20 22:00');
        $this->grant(6);
        $row = $this->rows('notices')->latest('id')->first();
        $notice = $this->rows('notices')->insertGetId($this->class->fields() + ['student_id' => $this->id, 'action_id' => $row->action_id,
            'notice_key' => random_bytes(32), 'kind' => 'award', 'data_json' => '{"label":"Test"}', 'visible_at' => now('UTC')]);
        $this->tick();
        $this->mini("notices/$notice/seen", [])->assertOk();
        $this->at('21 09:59:59');
        $this->grant(4);
        $id = $this->rows('outbox')->where('kind', 'digest')->sole()->id;
        $this->deliver($id);
        Http::assertSentCount(1);
        $this->at('21 10:00');
        $this->tick();
        $this->tick();
        $this->deliver($id);
        $this->deliver($id);
        Http::assertSentCount(2);
        Http::assertSent(fn ($r) => str_contains($r['text'], 'Ранковий підсумок') && str_contains($r['text'], '6 ⭐') && str_contains($r['text'], '4 ⭐') &&
            ! str_contains($r['text'], 'нагорода') && ! str_contains($r['text'], 'Private'));
        foreach ([false, true] as $enabled) {
            $this->mini('notifications', ['notify_awards' => $enabled, 'notify_tickets' => true])->assertOk();
            if (! $enabled) {
                $this->grant(9);
            }
        }
        $this->tick();
        $this->assertSame(2, $this->rows('outbox')->count());
    }

    public function test_delivery_reminder_checked_again_at_send(): void
    {
        Http::fake(['*' => Http::response(['ok' => true, 'result' => ['message_id' => 12]])]);
        $this->rows('exchanges')->update(['status' => 'scheduled']);
        foreach ([60, 30, 29, 30] as $i => $amount) {
            if ($i) {
                [$this->id,$this->token] = StarsWheelFixture::student($this->class, $i + 1);
            }
            $this->grant($amount);
            if ($i === 3) {
                $this->mini('notifications', ['notify_awards' => true, 'notify_tickets' => false])->assertOk();
            }
        }
        $this->at('21 12:59:59');
        $this->tick();
        $this->assertNull($this->rows('exchanges')->value('reminder_done_at'));
        $this->at('21 13:00');
        $this->tick();
        $this->tick();
        $reminders = $this->rows('outbox')->where('kind', 'remind')->orderBy('id')->get();
        $this->assertCount(2, $reminders);
        $this->rows('students')->where('id', $reminders[1]->student_id)->update(['notify_tickets' => 0]);
        foreach ($reminders as $box) {
            $this->deliver($box->id);
        }
        Http::assertSentCount(1);
        Http::assertSent(fn ($r) => str_contains($r['text'], 'квитків · <b>2</b>') && str_contains($r['text'], '<b>30 ⭐</b>')
            && str_contains($r['text'], '16:00') && str_ends_with($r['reply_markup']['inline_keyboard'][0][0]['web_app']['url'], '?tab=tickets'));
        $this->assertSame('cancelled', $this->rows('outbox')->find($reminders[1]->id)->status);
    }

    public function test_delivery_does_not_restore_suppressed_digest_events(): void
    {
        Http::fake(['*' => Http::response(['ok' => true, 'result' => ['message_id' => 12]])]);
        $this->at('20 22:00');
        $this->grant(6);
        foreach ([false, true] as $enabled) {
            $this->mini('notifications', ['notify_awards' => $enabled, 'notify_tickets' => true])->assertOk();
            $this->grant($enabled ? 5 : 7);
        }
        $this->at('21 10:12');
        $this->tick();
        $this->deliver($this->rows('outbox')->sole()->id);
        Http::assertSentCount(1);
        Http::assertSent(fn ($r) => str_contains($r['text'], 'Зірки від учителя · +5 ⭐') && ! str_contains($r['text'], '+6 ⭐') && ! str_contains($r['text'], '+7 ⭐'));
        $this->assertSame(18, $this->rows('students')->value('balance'));
    }

    public function test_delivery_evening_expiry(): void
    {
        $this->rows('exchanges')->update(['status' => 'scheduled', 'opens_at' => '2026-12-20 08:00:00',
            'remind_at' => '2026-12-20 19:55:00', 'closes_at' => '2026-12-21 09:00:00']);
        $this->grant(30);
        $this->at('20 21:55');
        $this->tick();
        $box = $this->rows('outbox')->where('kind', 'remind')->sole();
        $this->at('20 22:00');
        $this->deliver($box->id);
        $this->assertSame('cancelled', $this->rows('outbox')->find($box->id)->status);
        Http::assertNothingSent();
    }
}
