<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Services\Stars\ClassAccess;
use App\Services\Stars\ExchangeService;
use App\Services\Stars\StarsClock;
use App\Services\Stars\WheelPrizePack;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\StarsWheelFixture;
use Tests\TestCase;

final class StarsWheelTest extends TestCase
{
    private const ROOT = 'https://localhost/stars/';

    private $class;

    private $student;

    private $token;

    private $event;

    private $exchange;

    private ?string $packRoot = null;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        config(['stars.enabled' => true, 'stars.students' => true, 'stars.outbound' => false, 'stars.bot' => '7g', 'stars.teacher' => 1, 'app.url' => 'https://localhost']);
        $this->at('15:59:59');
        if (getenv('STARS_TEST_MYSQL') === '1') {
            StarsWheelFixture::mysql();
            DB::beginTransaction();
        } else {
            $this->assertSame(':memory:', DB::connection()->getDatabaseName());
            $this->artisan('migrate')->assertSuccessful();
        }
        $this->class = ClassAccess::current();
        $this->class->rows('human_terms')->update(['published_at' => now('UTC')]);
        [$this->student,$this->token] = StarsWheelFixture::student($this->class, 1);
        $this->event = $this->class->rows('wheel_events')->value('id');
        $this->exchange = $this->class->rows('exchanges')->value('id');
        $this->admin('exchange', [
            'name' => 'Test winter', 'opens_at' => '2026-12-21T10:00', 'closes_at' => '2026-12-21T16:00',
            'wheel_starts_at' => '2026-12-21T16:00', 'ticket_price' => 30, 'version' => 1, 'status' => 'scheduled',
        ])->assertOk()->assertJsonPath('version', 2);
    }

    protected function tearDown(): void
    {
        if ($this->packRoot) {
            File::deleteDirectory($this->packRoot);
        }
        if (getenv('STARS_TEST_MYSQL') === '1' && $this->app) {
            DB::rollBack();
        }
        parent::tearDown();
    }

    private function at(string $time): void
    {
        $this->travelTo(CarbonImmutable::parse("2026-12-21 $time", StarsClock::kyiv()));
    }

    private function admin(string $command, array $data = [], ?string $key = null)
    {
        $method = in_array($command, ['exchange', 'prizes']) ? 'PUT' : ($command === 'preview' ? 'GET' : 'POST');
        $url = str_starts_with($command, '/') ? substr($command, 1) : "wheel/events/$this->event/$command";

        return $this->withSession(['admin_logged_in' => true])->json($method, self::ROOT.'admin/'.$url, $data, ['Idempotency-Key' => $key ?? Str::uuid()->toString()]);
    }

    private function grant(int $amount): void
    {
        $this->admin('/ledger/grants', ['students' => [$this->student], 'amount' => $amount, 'note' => 'test', 'confirmed' => true])->assertOk();
    }

    private function mini(string $path)
    {
        return $this->getJson(self::ROOT.'mini/'.$path, ['Authorization' => 'Bearer '.$this->token]);
    }

    private function buy(int $quantity, string $key = 'buy', array $extra = [])
    {
        return $this->postJson(self::ROOT."mini/exchanges/$this->exchange/tickets",
            $extra + ['version' => 2, 'ticket_price' => 30, 'quantity' => $quantity], ['Authorization' => 'Bearer '.$this->token, 'Idempotency-Key' => $key]);
    }

    private function start(int $count): void
    {
        $this->grant(30 * $count);
        $this->buy($count)->assertOk()->assertJsonCount($count, 'tickets');
        $this->at('16:00:00');
        $this->admin('start')->assertOk();
        $this->assertSame($count, $this->class->rows('tickets')->distinct()->count('draw_order'));
    }

    private function current(): array
    {
        return ['ticket_id' => $this->class->rows('tickets')->where('status', 'current')->sole()->id];
    }

    private function pack(array $args = [], int $status = 0): string
    {
        if (! $this->packRoot) {
            $this->withoutMockingConsoleOutput();
            $this->packRoot = storage_path('framework/testing/wheel-'.Str::uuid());
            $this->app->usePublicPath($this->packRoot.'/public');
        }
        $code = Artisan::call('stars:wheel-prizes', $args + [
            '--class' => (string) $this->class->class_id, '--event' => (string) $this->event,
        ]);
        $output = Artisan::output();
        $this->assertSame($status, $code, $output);

        return $output;
    }

    public function test_pack_is_scoped_to_event_and_rehearsal_is_read_only(): void
    {
        $class = $this->class;
        $semester = $class->rows('semesters')->insertGetId($class->fields() + ['name' => 'Other', 'starts_at' => '2027-01-01 00:00:00']);
        $other = $class->rows('wheel_events')->insertGetId($class->fields() + [
            'semester_id' => $semester, 'name' => 'Other', 'status' => 'planned', 'wheel_starts_at' => '2027-05-01 10:00:00',
        ]);
        $class->rows('wheel_prizes')->insert($class->fields() + [
            'event_id' => $other, 'kind' => 'stars', 'prize_key' => 'stars/30', 'label' => '30 ⭐',
            'initial_qty' => 30, 'remaining_qty' => 20, 'stars_amount' => 30,
        ]);
        $saved = $class->rows('wheel_prizes')->sole();
        $this->pack(['--apply' => true, '--event' => (string) $other], 1);
        $this->pack(['--apply' => true]);
        $this->assertEquals($saved, $class->rows('wheel_prizes')->where('event_id', $other)->sole());
        $this->assertFalse($class->rows('product_allocations')->where('event_id', $other)->exists());
        $path = "wheel/rehearsal/$this->event";
        $url = self::ROOT.'admin/'.$path;
        $this->admin("/$path/start", ['student_id' => $this->student])->assertRedirect();
        $run = ['run' => $this->get($url)->assertOk()->viewData('run')['id']];
        $this->admin("/$path/spin", $run)->assertRedirect();
        $state = $this->getJson("$url/state")->assertOk()->json('result');
        $this->get("$url/screen")->assertOk()->assertSee('РЕПЕТИЦІЯ')->assertSee($state['unit']);
        $this->mini('tickets')->assertJsonMissingPath('rehearsal.thumbnail');
        $this->admin("/$path/shown", $run)->assertRedirect();
        $this->mini('tickets')->assertJsonPath('rehearsal.unit', $state['unit'])->assertJsonPath('rehearsal.thumbnail',
            str_replace('/images/', '/thumbs/', $state['sectors'][$state['target']]['image_url']));
        $this->admin("/$path/claim", $run)->assertRedirect();
        $this->admin("/$path/finish", $run)->assertRedirect();
        $this->assertSame(74, (int) $class->rows('product_allocations')->sum('quantity'));
        $this->assertSame(74, (int) $class->rows('products')->sum('quantity'));
        foreach (['tickets', 'spins', 'notices'] as $table) {
            $this->assertSame(0, $class->rows($table)->count());
        }
        Http::assertNothingSent();
    }

    public function test_pack_preflight_conflicts_and_manual_stock(): void
    {
        $this->assertStringContainsString('2026-12-21', $this->pack(['--events' => true]));
        $apply = ['--apply' => true];
        $this->pack($apply + ['--class' => '99999'], 1);
        $this->pack($apply + ['--event' => '99999'], 1);
        $this->assertStringContainsString('13 / 74', $this->pack(['--dry-run' => true]));
        $this->assertFalse(is_dir(public_path(WheelPrizePack::PUBLIC_DIR)));
        $this->assertSame(0, $this->class->rows('products')->count());
        $id = $this->admin('/wheel/products', ['name' => 'Lion mini 1 шт', 'quantity' => 16, 'value' => 5])->assertOk()->json('product_id');
        $this->assertStringContainsString('--map=lion_mini:ID', $this->pack($apply, 1));
        $this->assertSame(1, $this->class->rows('products')->count());
        $this->assertSame(0, $this->class->rows('product_allocations')->count());
        $this->pack($apply + ['--map' => ['lion_mini:999999']], 1);
        $this->admin('prizes', ['kind' => 'physical', 'quantity' => 15, 'product_id' => $id])->assertOk();
        $this->pack($apply + ['--map' => ["lion_mini:$id"]], 1);
        $this->admin('prizes', ['kind' => 'physical', 'quantity' => 16, 'expected' => 15, 'product_id' => $id])->assertOk();
        $this->pack($apply + ['--map' => ["lion_mini:$id"]]);
        $this->assertSame(13, $this->class->rows('products')->count());
        $this->admin('prizes', ['kind' => 'physical', 'quantity' => 3, 'expected' => 16, 'product_id' => $id])->assertOk();
        $this->assertStringContainsString('розбіжність', $this->pack($apply));
        $this->assertSame(3, $this->class->rows('product_allocations')->where('product_id', $id)->value('quantity'));
        $this->assertSame(16, $this->class->rows('wheel_prizes')->where('prize_key', 'sweets/lion_mini')->value('initial_qty'));
    }

    public function test_pack_corruption_rolls_back_including_audit_and_images(): void
    {
        $this->pack(['--events' => true]);
        $source = $this->packRoot.'/source';
        File::copyDirectory(base_path('docs/Stars_Wheel_Prizes_v1.0'), $source);
        $this->app->instance(WheelPrizePack::class, new WheelPrizePack($source));
        file_put_contents($source.'/thumbs/prize_13_harry_potter.webp', 'broken');
        $this->assertStringContainsString('SHA256', $this->pack(['--apply' => true], 1));
        foreach (['products', 'wheel_prizes', 'product_allocations'] as $table) {
            $this->assertSame(0, $this->class->rows($table)->count());
        }
        $this->assertSame(0, $this->class->rows('actions')->where('operation', 'wheel.prizes.import')->count());
        $this->assertFalse(is_dir(public_path(WheelPrizePack::PUBLIC_DIR)));
    }

    public function test_pack_import_all_images_replay_and_late_delivery(): void
    {
        $apply = ['--apply' => true];
        $this->admin('prizes', ['kind' => 'stars', 'stars_amount' => 50, 'quantity' => 2])->assertOk();
        $digital = $this->class->rows('wheel_prizes')->sole();
        $events = $this->class->rows('wheel_events')->get();
        $this->pack($apply);
        $this->assertEquals($events, $this->class->rows('wheel_events')->get());
        $this->assertEquals($digital, $this->class->rows('wheel_prizes')->find($digital->id));
        $this->assertSame(74, (int) $this->class->rows('product_allocations')->sum('quantity'));
        $this->assertSame(74, (int) $this->class->rows('products')->sum('quantity'));
        $this->assertCount(26, File::allFiles(public_path(WheelPrizePack::PUBLIC_DIR)));
        $this->get(self::ROOT.'admin/wheel')->assertOk()->assertSee('thumbs/lion_mini.webp')->assertSee('1 мінібатончик');
        $this->start(14);
        $items = app(WheelPrizePack::class)->items();
        foreach ($items as $key => $item) {
            // Only this isolated fixture forces the winner, the draw still goes through the real HTTP endpoint.
            $this->class->rows('wheel_prizes')->update(['is_enabled' => 0]);
            $this->class->rows('wheel_prizes')->where('prize_key', 'sweets/'.$key)->update(['is_enabled' => 1]);
            $ticket = $this->current();
            $spin = $this->admin('spin', $ticket)->assertOk()->json();
            $this->admin('spin', $ticket)->assertExactJson($spin);
            $url = self::ROOT."wheel/$this->event/";
            $state = $this->getJson($url.'state')->assertOk()->json('result');
            $this->assertSame($item['name'], $state['label']);
            $this->assertSame($item['unit'], $state['unit']);
            $this->assertSame('/assets/stars/wheel-prizes/1.0/images/'.$key.'.webp', $state['sectors'][$state['target']]['image_url']);
            $this->get($url.'screen')->assertOk()->assertSee($item['name'])->assertSee($item['unit'])->assertDontSee('quantity')->assertDontSee('Забрати');
            $this->admin('shown', $ticket)->assertOk();
            $this->mini('tickets')->assertOk()->assertJsonFragment(['prize' => $item['name'], 'unit' => $item['unit'],
                'asset' => '/assets/stars/wheel-prizes/1.0/thumbs/'.$key.'.webp', 'claimed' => false]);
            if ($key === 'lion_mini') {
                $lion = $spin['spin_id'];
                $this->assertStringContainsString('15/16', $this->pack($apply));
                $this->assertSame(15, $this->class->rows('products')->where('name', 'Lion Mini')->value('quantity'));
                $this->assertSame(1, $this->class->rows('actions')->where('operation', 'wheel.prizes.import')->count());
            }
        }
        $this->pack($apply + ['--withdraw' => true]);
        $this->assertSame(0, (int) $this->class->rows('product_allocations')->sum('quantity'));
        $this->assertSame(61, (int) $this->class->rows('products')->sum('quantity'));
        $this->get(self::ROOT.'admin/wheel')->assertOk()->assertSee('Бракує призів · 1');
        $ticket = $this->current();
        $this->admin('spin', $ticket)->assertConflict()->assertJsonPath('code', 'wheel_empty');
        $this->assertSame($ticket, $this->current());
        $this->admin('finish', $this->admin('preview')->json() + ['confirmed' => 1, 'exclude_students' => [$this->student]])
            ->assertOk()->assertJsonPath('claimed_count', 0);
        $this->pack($apply, 1);
        $this->assertSame(13, $this->class->rows('tickets')->where('status', 'used')->count());
        $this->mini('tickets')->assertJsonFragment(['prize' => 'Lion Mini', 'claimed' => false]);
        $this->admin("/wheel/spins/$lion/claim")->assertOk();
        $this->admin("/wheel/spins/$lion/claim")->assertOk();
        $this->assertSame(15, $this->class->rows('products')->where('name', 'Lion Mini')->value('quantity'));
        $notice = $this->class->rows('notices')->where('kind', 'wheel_claim')->sole();
        $this->assertSame('Lion Mini · 1 мінібатончик', json_decode($notice->data_json, true)['label']);
        $this->mini('tickets')->assertJsonFragment(['prize' => 'Lion Mini', 'claimed' => true]);
        Http::assertNothingSent();
    }

    public function test_manual_start_without_wheel_time(): void
    {
        $this->assertFalse(\Illuminate\Support\Facades\Schema::hasTable('stars_lab_snapshots'));
        $this->assertFalse(\Illuminate\Support\Facades\Route::has('stars.lab.snapshot'));
        $this->class->rows('wheel_events')->where('id', $this->event)->update(['wheel_starts_at' => null]);
        $this->admin('start')->assertConflict();
        $this->start(1);
        $this->assertNotEmpty($this->current());
    }

    public function test_queue_separates_batches_and_repairs_gaps_before_announcing_tickets(): void
    {
        $first = $this->student;
        $this->grant(90);
        $this->buy(3)->assertOk();
        [$this->student, $this->token] = StarsWheelFixture::student($this->class, 2);
        $this->grant(90);
        $this->buy(3)->assertOk();
        $this->at('16:00:00');
        $this->mini('tickets')->assertOk();
        $queue = fn () => $this->class->rows('tickets')->where('status', '!=', 'voided')->orderBy('draw_order')->get();
        $closed = $queue();
        $this->assertSame(range(1, 6), $closed->pluck('draw_order')->all());
        $this->assertEqualsCanonicalizing(range(1, 6), $closed->pluck('ticket_no')->all());
        foreach ($closed as $i => $ticket) {
            if ($i) {
                $this->assertNotSame($closed[$i - 1]->student_id, $ticket->student_id);
            }
        }

        $void = $closed[2];
        $this->admin("tickets/$void->id/void", ['reason' => 'mistake'])->assertOk();
        $this->admin('start')->assertOk();
        $other = $void->student_id === $first ? $this->student : $first;
        $live = $queue();
        $this->assertSame([$other, $void->student_id, $other, $void->student_id, $other], $live->pluck('student_id')->all());
        $this->assertSame([1, 2, 4, 5, 6], $live->pluck('draw_order')->all());
        foreach ($live as $i => $ticket) {
            $this->assertSame($ticket->id, $this->current()['ticket_id']);
            $this->getJson(self::ROOT."wheel/$this->event/state")->assertOk()
                ->assertJsonPath('current.number', $ticket->ticket_no)
                ->assertJsonPath('next.number', $live->get($i + 1)?->ticket_no);
            $this->admin('skip', $this->current())->assertOk();
        }
        $this->assertSame(5, $this->class->rows('tickets')->where('status', 'skipped')->count());
    }

    public function test_only_unavoidable_consecutive_tickets_remain_when_one_student_has_a_majority(): void
    {
        $first = $this->student;
        $this->grant(120);
        $this->buy(4)->assertOk();
        [$this->student, $this->token] = StarsWheelFixture::student($this->class, 2);
        $this->grant(30);
        $this->buy(1)->assertOk();
        $this->at('16:00:00');
        $this->admin('start')->assertOk();
        $this->assertSame([$first, $this->student, $first, $first, $first],
            $this->class->rows('tickets')->orderBy('draw_order')->pluck('student_id')->all());
    }

    public function test_rehearsal_is_private_and_does_not_write_stars_data(): void
    {
        [, $other] = StarsWheelFixture::student($this->class, 2);
        $this->grant(30);
        $this->buy(1)->assertOk();
        $this->admin('prizes', ['kind' => 'stars', 'stars_amount' => 50, 'quantity' => 1])->assertOk();
        $path = "wheel/rehearsal/$this->event";
        $url = self::ROOT.'admin/'.$path;
        $writes = [];
        DB::listen(function ($query) use (&$writes) {
            if (preg_match('/^(insert|update|delete|replace).*stars_/i', $query->sql)) {
                $writes[] = $query->sql;
            }
        });
        $this->get($url)->assertOk()->assertSee('Secret Name 1');
        $this->admin("/$path/start", ['student_id' => 999999])->assertNotFound();
        $this->admin("/$path/start", ['student_id' => $this->student])->assertRedirect();
        $run = ['run' => $this->get($url)->assertOk()->viewData('run')['id']];
        $this->getJson("$url/state")->assertJsonPath('current.alias', 'Alias 1')->assertJsonPath('current.number', 1);
        $this->admin("/$path/spin", $run)->assertRedirect();
        $this->admin("/$path/spin", $run)->assertConflict();
        $this->get("$url/screen")->assertOk()->assertSee('РЕПЕТИЦІЯ')->assertDontSee('Secret Name');
        $this->getJson("$url/state")->assertJsonPath('result.label', '50 ⭐');
        $this->mini('tickets')->assertJsonPath('rehearsal.label', null);
        $this->admin("/$path/shown", $run)->assertRedirect();
        $this->admin("/$path/claim", $run)->assertRedirect();
        $this->mini('tickets')->assertJsonPath('rehearsal.claimed', true)->assertJsonPath('rehearsal.label', '50 ⭐');
        $this->getJson(self::ROOT.'mini/tickets', ['Authorization' => 'Bearer '.$other])->assertOk()->assertJsonMissingPath('rehearsal');
        $this->admin("/$path/finish", $run)->assertRedirect();
        $this->mini('tickets')->assertOk()->assertJsonMissingPath('rehearsal');
        $this->getJson("$url/state")->assertJsonPath('finished', true);
        $this->assertSame([], $writes);
        $this->at('16:00:00');
        $this->admin('start')->assertOk();
        $this->admin('spin', $this->current())->assertOk()->assertJsonPath('result.label', '50 ⭐');
    }

    public function test_temporary_ticket_expiry_and_stale_controls(): void
    {
        $path = "wheel/rehearsal/$this->event";
        $url = self::ROOT.'admin/'.$path;
        $student = ['student_id' => $this->student];
        $this->admin("/$path/start", $student)->assertRedirect();
        $old = ['run' => $this->get($url)->viewData('run')['id']];
        $this->getJson("$url/state")->assertJsonPath('current.number', 'Т-1');
        $this->admin("/$path/spin", $old)->assertUnprocessable();
        $this->admin("/$path/start", $student)->assertConflict();
        $this->travel(61)->minutes();
        $this->getJson("$url/state")->assertJsonPath('current', null)->assertJsonPath('finished', true);
        $this->admin("/$path/start", $student)->assertRedirect();
        $this->admin("/$path/finish", $old)->assertConflict();
        $this->getJson("$url/state")->assertJsonPath('finished', false);
        $this->assertSame(0, $this->class->rows('tickets')->count());
        $this->assertSame('scheduled', $this->class->rows('exchanges')->value('status'));
    }

    public function test_close_replay_limits_correction_and_next_event(): void
    {
        $this->grant(180);
        $this->mini('tickets')->assertJsonPath('offer.available', 6);
        $this->buy(7)->assertConflict();
        $this->buy(1, 'price', ['ticket_price' => 1])->assertConflict();
        $this->buy(1, 'version', ['version' => 1])->assertConflict();
        $this->buy(1, 'owner', ['student_id' => $this->student])->assertNotFound();
        $result = $this->buy(5)->assertOk()->assertJsonCount(5, 'tickets')->json();
        $this->buy(4)->assertConflict();
        $this->at('16:00:00');
        $this->buy(5)->assertExactJson($result);
        $this->buy(1, 'late')->assertConflict();
        $this->assertSame(2, $this->class->rows('semesters')->count());
        $this->assertSame(5, $this->class->rows('tickets')->count());
        $this->assertSame(1, $this->class->rows('transactions')->where('kind', 'ticket')->count());
        $this->mini('me')->assertJsonPath('balance', 30)->assertJsonPath('available', 0);
        $id = $result['tickets'][0]['id'];
        $this->admin("tickets/$id/void", ['reason' => 'mistake'])->assertOk();
        $this->admin("tickets/$id/void", ['reason' => 'again'])->assertConflict();
        $this->mini('me')->assertJsonPath('balance', 60)->assertJsonPath('available', 0);
        $next = $this->class->rows('exchanges')->value('next_semester_id');
        $this->assertEquals(0, $this->class->rows('transactions')->where('limit_semester_id', $next)->sum('limit_delta'));
        $this->event = $this->admin('/wheel/events', ['semester_id' => $next, 'name' => 'Test 2'])->assertOk()->json('event_id');
        $window = ['version' => 0, 'name' => 'Test 2', 'status' => 'scheduled', 'ticket_price' => 17, 'opens_at' => '2026-12-21T16:00', 'closes_at' => '2026-12-22T11:00'];
        $this->admin('exchange', $window + ['wheel_starts_at' => '2026-12-22T10:59'])->assertUnprocessable();
        $this->admin('exchange', $window)->assertOk();
        $this->admin('exchange', $window)->assertConflict();
        $this->grant(34);
        $this->mini('tickets')->assertJsonPath('offer.available', 2)->assertJsonPath('offer.ticket_price', 17);
        $this->exchange = $this->class->rows('exchanges')->where('event_id', $this->event)->value('id');
        $this->buy(2, 'second', ['ticket_price' => 17, 'version' => 1])->assertOk();
        $this->travelTo(CarbonImmutable::parse('2026-12-22 11:00', StarsClock::kyiv()));
        $this->mini('tickets')->assertJsonPath('offer', null);
        $this->admin('start')->assertOk();
        $this->admin('finish', $this->admin('preview')->json() + ['confirmed' => 1])->assertJsonPath('total', 34);
        $this->mini('me')->assertJsonPath('balance', 94)->assertJsonPath('available', 0);
    }

    public function test_recovery_projection_claim_and_grouped_refunds(): void
    {
        $this->admin('prizes', ['kind' => 'stars', 'stars_amount' => 50, 'quantity' => 1])->assertOk();
        $this->start(3);
        $ticket = $this->current();
        $this->postJson(self::ROOT."admin/wheel/events/$this->event/spin", $ticket, ['Authorization' => 'Bearer '.$this->token])->assertForbidden();
        $this->getJson(self::ROOT."wheel/$this->event/state", ['Authorization' => 'Bearer '.$this->token])->assertForbidden();
        $old = $this->admin('preview')->json();
        $spin = $this->admin('spin', $ticket, 'spin')->assertOk()->json();
        $this->admin('spin', $ticket, 'spin')->assertExactJson($spin);
        $this->admin('spin', $ticket)->assertExactJson($spin);
        $this->assertSame(0, $this->class->rows('wheel_prizes')->value('remaining_qty'));
        $this->assertSame(1, $this->class->rows('spins')->count());
        $this->assertSame(50, $this->class->rows('students')->value('balance'));
        foreach (['me', 'tickets', 'history', 'profile'] as $path) {
            $this->mini($path)->assertExactJson(['drawing' => true, 'message' => 'Триває розіграш']);
        }
        config(['stars.outbound' => true, 'stars.token' => 'synthetic']);
        Http::fake(['https://api.telegram.org/botsynthetic/sendMessage' => Http::response(['ok' => true, 'result' => ['message_id' => 1]])]);
        $owner = $this->class->rows('students')->sole();
        app(\App\Services\Stars\TelegramClient::class)->reply($owner->telegram_id, [$this->class, $owner, 'balance']);
        Http::assertSent(fn ($r) => $r['parse_mode'] === 'HTML' && str_contains($r['text'], '<b>Триває розіграш</b>')
            && ! str_contains($r['text'], '50') && ! str_contains($r['text'], 'Мій баланс'));
        config(['stars.outbound' => false]);
        $url = self::ROOT."wheel/$this->event/";
        $state = $this->getJson($url.'state')->assertOk()->assertJsonPath('current.alias', 'Alias 1')->assertJsonPath('next.alias', 'Alias 1')->json();
        $this->getJson($url.'state')->assertExactJson($state);
        $this->assertSame('50 ⭐', $state['result']['sectors'][$state['result']['target']]['name']);
        $this->assertCount(77, $state['result']['sectors']);
        $screen = $this->get($url.'screen')->assertOk()->assertSee('Alias 1')
            ->assertSee('--spin-duration: 5s')->assertSee('spinDurationSeconds = 5;')
            ->assertDontSee('CherryCamp')->assertDontSee('<audio', false)->assertDontSee('playAudio')->assertDontSee('.mp3')->getContent();
        foreach (['Secret Name', 'Private 1', '9876501', 'student_id', 'ticket_id', 'full_name', 'balance', 'quantity', 'data-spin', 'data-claim', '<button', '<form', '/catch', 'Крутити', 'Забрати'] as $private) {
            $this->assertStringNotContainsString($private, $screen.json_encode($state));
        }
        $claim = '/wheel/spins/'.$spin['spin_id'].'/claim';
        $this->admin($claim)->assertConflict();
        $this->admin('shown', $ticket)->assertOk();
        $this->admin('shown', $ticket)->assertOk();
        $this->admin($claim)->assertOk();
        $this->admin($claim)->assertOk();
        $notice = $this->class->rows('notices')->where('kind', 'wheel_claim')->sole();
        $box = $this->class->rows('outbox')->find($notice->outbox_id);
        $message = \App\Services\Stars\Scheduling\Message::build($this->class, $this->class->rows('students')->sole(), $box);
        $this->assertStringContainsString('Приз Колеса фортуни вручено', $message['text']);
        $this->assertStringContainsString('50 ⭐', $message['text']);
        $this->assertStringContainsString('spin_id='.$spin['spin_id'], $message['reply_markup']['inline_keyboard'][0][0]['web_app']['url']);
        $this->assertSame(1, $this->class->rows('notices')->where('kind', 'wheel_claim')->count());
        $this->admin('skip', $ticket)->assertConflict();
        $this->admin('skip', $this->current())->assertOk();
        $this->admin('skip', $this->current())->assertOk();
        $this->admin('finish', $old + ['confirmed' => 1])->assertConflict();
        $summary = $this->admin('preview')->assertJsonPath('count', 2)->assertJsonPath('total', 60)->json();
        $this->admin('finish', $summary + ['confirmed' => 1])->assertOk();
        $posts = $this->class->rows('transactions')->count();
        $this->admin('finish', $summary + ['confirmed' => 1])->assertJsonPath('total', 60);
        $this->assertSame($posts, $this->class->rows('transactions')->count());
        $student = $this->class->rows('students')->sole();
        $this->assertSame(110, $student->balance);
        $this->assertSame(140, $student->total_earned_stars);
        $next = $this->class->rows('exchanges')->value('next_semester_id');
        $this->assertEquals(110, $this->class->rows('transactions')->where('limit_semester_id', $next)->sum('limit_delta'));
        $this->assertSame(1, $this->class->rows('notices')->where('kind', 'ticket_return')->count());
        $this->mini('me')->assertJsonPath('available', 0);
        $this->mini('tickets')->assertJsonFragment(['prize' => '50 ⭐', 'claimed' => true])->assertJsonFragment(['status' => 'refunded']);
    }

    public function test_chest_uses_the_prepared_artwork_on_both_projectors_and_keeps_the_won_item_name(): void
    {
        $image = '/assets/stars/ui/chest_winter.png';
        $this->assertFileExists(public_path(ltrim($image, '/')));
        $items = $this->class->rows('items')->where('channel', 'wheel')->pluck('name', 'id');
        $this->admin('prizes', ['kind' => 'chest', 'quantity' => 1, 'items' => $items->keys()->all()])->assertOk();
        $check = function (string $url) use ($image, $items) {
            $result = $this->getJson("$url/state")->assertOk()->json('result');
            $this->assertSame([$image], array_unique(array_column($result['sectors'], 'image_url')));
            $this->assertContains($result['label'], $items->all());
            $this->get("$url/screen")->assertOk()
                ->assertSee('src="'.$image.'" alt="Скриня з прикрасою"', false)
                ->assertSee('src="'.$image.'" alt="'.e($result['label']).'"', false)
                ->assertSee($result['label'])->assertDontSee('<strong>Скриня з прикрасою</strong>', false);
        };

        $path = "wheel/rehearsal/$this->event";
        $url = self::ROOT.'admin/'.$path;
        $this->admin("/$path/start", ['student_id' => $this->student])->assertRedirect();
        $run = ['run' => $this->get($url)->assertOk()->viewData('run')['id']];
        $this->admin("/$path/spin", $run)->assertRedirect();
        $check($url);
        $this->admin("/$path/finish", $run)->assertRedirect();
        $this->start(1);
        $this->admin('spin', $this->current())->assertOk();
        $check(self::ROOT."wheel/$this->event");
    }

    public function test_existing_rehearsal_and_saved_spin_show_legacy_chests_without_rewriting_results(): void
    {
        $items = $this->class->rows('items')->where('channel', 'wheel')->pluck('id');
        $this->admin('prizes', ['kind' => 'chest', 'quantity' => 1, 'items' => $items->all()])->assertOk();
        $this->start(1);
        $result = $this->admin('spin', $this->current())->assertOk()->json('result');
        // Before 2.0.4, chest sectors only had a name and a null image, even when the chest won.
        foreach ($result['sectors'] as $i => $sector) {
            $result['sectors'][$i]['image_url'] = null;
        }
        $result['sectors'][0] = ['name' => '30 ⭐', 'image_url' => null];
        $result['sectors'][1]['image_url'] = '/assets/stars/products/existing.png';
        $saved = json_encode($result, JSON_THROW_ON_ERROR);
        $this->class->rows('spins')->update(['result_json' => $saved]);
        $key = 'stars:wheel:rehearsal:'.$this->class->class_id;
        $run = ['student' => $this->student, 'event' => $this->event, 'phase' => 'spin',
            'ticket' => ['number' => 'Т-1', 'alias' => 'Alias 1'], 'result' => $result];
        cache()->put($key, $run, 3600);

        foreach (["admin/wheel/rehearsal/$this->event", "wheel/$this->event"] as $path) {
            $url = self::ROOT.$path;
            $this->getJson("$url/state")->assertOk()
                ->assertJsonPath('result.sectors.0.image_url', null)
                ->assertJsonPath('result.sectors.1.image_url', '/assets/stars/products/existing.png')
                ->assertJsonPath('result.sectors.2.image_url', '/assets/stars/ui/chest_winter.png')
                ->assertJsonPath('result.sectors.'.$result['target'].'.image_url', '/assets/stars/ui/chest_winter.png')
                ->assertJsonPath('result.label', $result['label']);
            $this->get("$url/screen")->assertOk()
                ->assertSee('src="/assets/stars/ui/chest_winter.png" alt="Скриня з прикрасою"', false)
                ->assertSee('src="/assets/stars/ui/chest_winter.png" alt="'.e($result['label']).'"', false)
                ->assertDontSee('<strong>Скриня з прикрасою</strong>', false);
        }
        $this->assertSame($run, cache()->get($key));
        $this->assertEquals($result, json_decode($this->class->rows('spins')->sole()->result_json, true));
        $this->assertSame(1, $this->class->rows('inventory')->count());
    }

    public function test_inventory_eligibility_and_empty_pool(): void
    {
        $items = $this->class->rows('items')->where('channel', 'wheel')->whereNull('base_price')->pluck('id')->all();
        $this->assertCount(3, $items);
        $this->admin('prizes', ['kind' => 'chest', 'quantity' => 5])->assertUnprocessable();
        $this->admin('prizes', ['kind' => 'chest', 'quantity' => 5, 'items' => $items])->assertOk();
        $this->grant(120);
        $this->buy(4)->assertOk();
        [$this->student,$this->token] = StarsWheelFixture::student($this->class, 2);
        $this->grant(120);
        $this->buy(4)->assertOk();
        $this->at('16:00:00');
        $this->mini('tickets')->assertJsonCount(4, 'tickets');
        $this->admin('start')->assertOk();
        $first = $this->class->rows('tickets')->where('status', 'current')->value('student_id');
        for ($i = 0; $i < 3; $i++) {
            $ticket = $this->current();
            $this->admin('spin', $ticket)->assertOk();
            $this->admin('shown', $ticket)->assertOk();
            $this->admin('skip', $this->current())->assertOk();
        }
        $this->assertSame(3, $this->class->rows('inventory')->where('student_id', $first)->distinct()->count('item_id'));
        $this->get(self::ROOT.'admin/wheel')->assertOk()->assertSee('Бракує призів · 1');
        $this->admin('prizes', ['kind' => 'chest', 'quantity' => 2, 'expected' => 2, 'items' => [$items[0]], 'reason' => 'test'])->assertConflict();
        $fourth = $this->current();
        $this->admin('spin', $fourth)->assertConflict()->assertJsonPath('code', 'wheel_empty');
        $this->assertSame($fourth, $this->current());
        $this->assertSame(2, $this->class->rows('wheel_prizes')->value('remaining_qty'));
        $this->admin('skip', $fourth)->assertOk();
        $this->admin('spin', $this->current())->assertOk();
        $this->assertSame(4, $this->class->rows('inventory')->count());
        $this->assertSame(3, $this->class->rows('inventory')->distinct()->count('item_id'));
        $this->assertSame(1, $this->class->rows('wheel_prizes')->value('remaining_qty'));
        foreach (['discounts', 'order_lines'] as $table) {
            try {
                DB::transaction(function () use ($table, $items, $first) {
                    $this->class->rows($table)->insert($this->class->fields() + ['item_id' => $items[0]] + ($table === 'discounts'
                        ? ['action_id' => $this->class->rows('actions')->value('id'), 'mode' => 'manual', 'percent_off' => 10, 'starts_at' => now(), 'ends_at' => now()->addDay(), 'status' => 'scheduled']
                        : ['transaction_id' => $this->class->rows('transactions')->where('student_id', $first)->value('id'), 'student_id' => $first, 'base_price' => 10, 'paid_price' => 10, 'percent_off' => 0]));
                });
                $this->fail('Wheel items must not be sold or discounted.');
            } catch (\Illuminate\Database\QueryException $e) {
                $this->assertSame('23000', (string) $e->getCode());
            }
        }
    }

    private function drawGiftsForTwoStudents(): array
    {
        $id = $this->admin('/wheel/products', ['name' => 'Lion Mini', 'quantity' => 5, 'value' => 0])->assertOk()->json('product_id');
        $this->admin('prizes', ['kind' => 'physical', 'quantity' => 5, 'product_id' => $id])->assertOk();
        $first = $this->student;
        $this->grant(60);
        $this->buy(2)->assertOk();
        [$this->student, $this->token] = StarsWheelFixture::student($this->class, 2);
        $this->grant(60);
        $this->buy(2, 'second')->assertOk();
        $this->at('16:00:00');
        $this->admin('start')->assertOk();
        for ($i = 0; $i < 4; $i++) {
            $ticket = $this->current();
            $this->admin('spin', $ticket)->assertOk();
            $this->admin('shown', $ticket)->assertOk();
        }

        return [$first, $this->student];
    }

    public function test_finish_hands_over_all_prizes_once_and_groups_notifications_per_student(): void
    {
        $this->drawGiftsForTwoStudents();
        $class = $this->class;
        $form = $this->get(self::ROOT.'admin/wheel')->assertOk()->assertSee('Завершити подію')
            ->assertSee('Призів до вручення · 4')->assertSee('name="notify" value="1" checked', false)
            ->assertSee('name="exclude_students[]"', false)->assertSee('Secret Name 2');
        $input = $form->viewData('preview') + ['confirmed' => 1];
        $this->admin('finish', $input + ['exclude_students' => [999999]])->assertUnprocessable();
        $this->admin('finish', $input + ['notify' => 'maybe'])->assertUnprocessable();
        $this->admin('claim-many', $input)->assertConflict();
        $this->assertSame(0, $class->rows('spins')->whereNotNull('claimed_at')->count());
        $result = $this->admin('finish', $input, 'finish-once')->assertOk()
            ->assertJsonPath('claimed_count', 4)->assertJsonPath('student_count', 2)->assertJsonPath('pending', [])->json();
        $this->admin('finish', $input, 'finish-once')->assertExactJson($result);
        $this->admin('finish', $input)->assertExactJson($result);
        $this->admin('finish', $input + ['notify' => 0], 'finish-once')->assertConflict();
        $this->assertSame(4, $class->rows('spins')->whereNotNull('claimed_at')->distinct()->count('claim_action_id'));
        $this->assertSame(4, $class->rows('notices')->where('kind', 'wheel_claim')->count());
        $this->assertSame(2, $class->rows('notices')->where('kind', 'wheel_claim')->distinct()->count('outbox_id'));
        $this->assertSame(1, $class->rows('products')->sole()->quantity);
        $this->assertSame(1, $class->rows('product_allocations')->sole()->quantity);
        $this->assertSame(4, $class->rows('tickets')->where('status', 'used')->count());
        $this->mini('tickets')->assertJsonPath('tickets.0.claimed', true)->assertJsonPath('tickets.1.claimed', true);
        $this->get(self::ROOT.'admin/wheel')->assertOk()->assertSee('Вручено')->assertDontSee('Масове вручення');
        Http::assertNothingSent();
    }

    public function test_finish_excludes_all_wins_of_one_student_and_can_claim_after_finish_silently(): void
    {
        [$first, $second] = $this->drawGiftsForTwoStudents();
        $class = $this->class;
        $url = self::ROOT."admin/wheel/events/$this->event/";
        $input = ['preview' => $this->admin('preview')->json('preview'), 'confirmed' => '1', 'notify' => '0',
            'exclude_students' => [(string) $second], 'action_key' => (string) Str::uuid()];
        $this->post($url.'finish', $input)->assertRedirect()->assertSessionHas('success', fn ($s) => str_contains($s, 'Вручено призів · 2'));
        $event = $class->rows('wheel_events')->sole();
        $this->assertSame('finished', $event->status);
        $this->assertSame(2, $class->rows('spins')->where('student_id', $first)->whereNotNull('claimed_at')->count());
        $this->assertSame(2, $class->rows('spins')->where('student_id', $second)->whereNull('claimed_at')->count());
        $this->mini('tickets')->assertJsonPath('tickets.0.claimed', false)->assertJsonPath('tickets.1.claimed', false);
        $form = $this->get(self::ROOT."admin/wheel?event=$this->event")->assertOk()->assertSee('Масове вручення')
            ->assertSee('Підтвердити вручення')->assertDontSee('Secret Name 1');
        $batch = $form->viewData('preview') + ['confirmed' => 1, 'notify' => 0];
        $this->postJson($url.'claim-many', $batch, ['Authorization' => 'Bearer '.$this->token])->assertForbidden();
        $this->admin('claim-many', $batch + ['class_id' => 99999])->assertNotFound();
        $this->admin('claim-many', $batch + ['exclude_students' => [$second]])->assertUnprocessable();
        $this->admin('claim-many', ['confirmed' => 0] + $batch)->assertUnprocessable();
        $this->admin('claim-many', $input)->assertConflict();
        $result = $this->admin('claim-many', $batch, 'late')->assertOk()->assertJsonPath('claimed_count', 2)->json();
        $this->admin('claim-many', $batch, 'late')->assertExactJson($result);
        $this->admin('claim-many', $batch)->assertConflict();
        $this->assertEquals($event, $class->rows('wheel_events')->sole());
        $this->assertSame(0, $class->rows('notices')->where('kind', 'wheel_claim')->count());
        $this->assertSame(1, $class->rows('products')->sole()->quantity);
        $this->mini('tickets')->assertJsonPath('tickets.0.claimed', true)->assertJsonPath('tickets.1.claimed', true);
        Http::assertNothingSent();
    }

    public function test_bulk_handover_rolls_back_and_rejects_an_outdated_selection(): void
    {
        $this->drawGiftsForTwoStudents();
        $class = $this->class;
        $input = $this->admin('preview')->json() + ['confirmed' => 1];
        $remaining = 2;
        DB::listen(function ($q) use (&$remaining) {
            if (str_starts_with($q->sql, 'insert into') && str_contains($q->sql, 'stars_notices') && --$remaining === 0) {
                throw new \RuntimeException('Simulated interruption during handover');
            }
        });
        $this->admin('finish', $input)->assertStatus(500);
        $this->assertSame('live', $class->rows('wheel_events')->sole()->status);
        $this->assertSame(0, $class->rows('spins')->whereNotNull('claimed_at')->count());
        $this->assertSame(0, $class->rows('notices')->where('kind', 'wheel_claim')->count());
        $spin = $class->rows('spins')->first();
        $this->admin("/wheel/spins/$spin->id/claim")->assertOk();
        $this->admin('finish', $input)->assertConflict();
        $this->admin('finish', $this->admin('preview')->json() + ['confirmed' => 1])->assertJsonPath('claimed_count', 3);
        $this->assertSame(4, $class->rows('notices')->where('kind', 'wheel_claim')->count());
    }

    public function test_physical_stock_rollback_then_late_handover_and_legacy_catches(): void
    {
        $source = new Product(['name' => 'Gift', 'quantity' => 5, 'value' => 1]);
        $source->id = 31;
        $source->save();
        $this->admin('prizes', ['kind' => 'physical', 'quantity' => 1, 'product_id' => $source->id])->assertNotFound();
        $created = $this->admin('/wheel/products', ['name' => 'Stars Gift', 'quantity' => 1, 'value' => 2])->assertOk()->json();
        $this->admin('prizes', ['kind' => 'physical', 'quantity' => 1, 'product_id' => $created['product_id']])->assertOk();
        $native = $this->class->rows('wheel_prizes')->sole();
        $this->assertNull($native->remaining_qty);
        $product = $this->class->rows('products')->where('id', $native->native_prize_key);
        $this->assertSame('Stars Gift', $product->value('name'));
        $this->assertNull(Product::find($native->native_prize_key));
        $this->get('/products')->assertOk()->assertSee('bulk-update-products')->assertSee('Gift')->assertDontSee('Stars Gift');
        $this->get('/products/'.$native->native_prize_key.'/edit')->assertNotFound();
        $this->patch('/products/bulk-update', ['products' => [['id' => $native->native_prize_key, 'quantity' => 50, 'value' => 1]]]);
        $this->post('/fortune/catch', ['id_product' => $native->native_prize_key]);
        $this->postJson('/fortune-2/catch', ['product_ids' => [$native->native_prize_key]])->assertUnprocessable();
        $this->assertSame(1, $product->value('quantity'));
        $this->start(2);
        $ticket = $this->current();
        $fail = true;
        DB::listen(function ($q) use (&$fail) {
            if ($fail && str_starts_with($q->sql, 'insert into') && str_contains($q->sql, 'stars_spins')) {
                $fail = false;
                throw new \RuntimeException('Test interruption after reservation');
            }
        });
        $this->admin('spin', $ticket, 'retry')->assertStatus(500);
        $this->assertFalse($fail);
        $this->assertSame(1, $product->value('quantity'));
        $this->assertSame(0, $this->class->rows('spins')->count());
        $this->assertSame($ticket, $this->current());
        $spin = $this->admin('spin', $ticket, 'retry')->assertOk()->json('spin_id');
        $this->assertSame(0, $product->value('quantity'));
        $summary = $this->admin('preview')->assertJsonPath('count', 1)->assertJsonCount(1, 'pending')->json();
        $this->admin('finish', $summary + ['confirmed' => 1])->assertOk();
        $this->admin('shown', $ticket)->assertOk();
        $this->mini('tickets')->assertJsonFragment(['prize' => 'Stars Gift', 'claimed' => false]);
        $this->admin("/wheel/spins/$spin/claim")->assertOk();
        $this->assertSame(0, $product->value('quantity'));
        $this->assertSame(5, $source->refresh()->quantity);
        $this->get('/fortune')->assertOk();
        $this->get('/fortune-2')->assertOk()->assertSee('--spin-duration: 11.8s')->assertSee('<audio', false)
            ->assertSee('playAudio()')->assertDontSee('wheel.css');
        $this->post('/fortune/catch', ['id_product' => $source->id])->assertRedirect();
        $this->post('/fortune-2/catch', ['product_ids' => [$source->id]])->assertRedirect();
        $this->assertSame(3, $source->refresh()->quantity);
    }

    public function test_physical_catalog_reserves_across_events_and_rejects_stale_edits(): void
    {
        $data = ['name' => 'Book', 'quantity' => 4, 'value' => 5];
        $created = $this->admin('/wheel/products', $data, 'create-book')->assertOk()->json();
        $id = $created['product_id'];
        $this->admin('/wheel/products', $data, 'create-book')->assertExactJson($created);
        $this->admin('/wheel/products', ['quantity' => 1] + $data, 'create-book')->assertConflict();
        $this->assertSame(1, $this->class->rows('products')->count());
        $this->get(self::ROOT.'admin/wheel/products')->assertOk()->assertSee('Book');
        $this->get(self::ROOT.'admin/wheel')->assertOk()->assertSee('Book');
        $stock = ['kind' => 'physical', 'product_id' => $id, 'quantity' => 3];
        $this->admin('prizes', $stock)->assertOk();
        $this->admin('prizes', ['expected' => 1] + $stock)->assertConflict();
        $edit = fn ($change) => $this->putJson(self::ROOT."admin/wheel/products/$id", $change + $data + [
            'version' => 1, 'action_key' => (string) Str::uuid(),
        ]);
        $edit(['class_id' => 9999])->assertNotFound();
        $edit(['quantity' => 2])->assertUnprocessable();
        $edit(['name' => 'Novel'])->assertOk()->assertJsonPath('version', 2);
        $edit(['name' => 'Stale'])->assertConflict();
        $this->assertSame('Novel', $this->class->rows('wheel_prizes')->value('label'));
        $this->start(1);
        $first = $this->event;
        $next = $this->class->rows('exchanges')->value('next_semester_id');
        $this->event = $this->admin('/wheel/events', ['semester_id' => $next, 'name' => 'Summer'])->assertOk()->json('event_id');
        $this->admin('prizes', $stock)->assertUnprocessable();
        $this->admin('prizes', ['quantity' => 1] + $stock)->assertOk();
        $second = $this->event;
        $this->event = $first;
        $ticket = $this->current();
        $this->admin('spin', $ticket)->assertOk();
        $edit(['version' => 2])->assertConflict();
        $this->assertSame(3, $this->class->rows('products')->value('quantity'));
        $this->assertSame(2, $this->class->rows('product_allocations')->where('event_id', $first)->value('quantity'));
        $this->admin('finish', $this->admin('preview')->json() + ['confirmed' => 1])->assertOk();
        $this->event = $second;
        $this->admin('prizes', $stock + ['expected' => 1])->assertOk();
        $this->assertSame(0, DB::table('products')->count());
    }

    public function test_views_schedule_and_reminders(): void
    {
        foreach (['16:00' => '21 13:00', '13:00' => '21 10:00', '11:00' => '20 21:55', '01:00' => '20 21:55', '00:30' => '20 21:30'] as $close => $expected) {
            $this->assertSame($expected, ExchangeService::reminder(CarbonImmutable::parse("2026-12-21 $close", StarsClock::kyiv()))->setTimezone(StarsClock::kyiv())->format('d H:i'));
        }
        $this->getJson(self::ROOT.'admin/wheel/reminder?closes_at=2026-12-21T11%3A00')->assertJsonPath('local', '2026-12-20T21:55');
        foreach (['wheel', 'settings'] as $path) {
            $this->get(self::ROOT.'admin/'.$path)->assertOk()->assertSee('Обмін зірками')->assertSee('Test winter')->assertSee('2026-12-21 13:00');
        }
        $this->get(self::ROOT."wheel/$this->event/screen")->assertOk()->assertSee('Колесо фортуни')
            ->assertDontSee('CherryCamp')->assertDontSee('data-audio');
        $this->start(2);
        $this->get(self::ROOT.'admin/wheel')->assertOk()->assertSee('Пропустити')->assertSee('Завершити подію');
        $this->get(self::ROOT."wheel/$this->event/screen")->assertOk()->assertSee('Далі')->assertDontSee('<button', false);
        $this->get(self::ROOT.'app')->assertOk()->assertSee('Мої квитки');
    }

    public function test_batch_payment_digital_spin_and_finish_all_roll_back_on_failure(): void
    {
        $this->grant(120);
        $fail = '';
        $remaining = 0;
        DB::listen(function ($q) use (&$fail, &$remaining) {
            if ($fail && str_starts_with($q->sql, 'insert into') && str_contains($q->sql, $fail) && --$remaining === 0) {
                $fail = '';
                throw new \RuntimeException('Simulated interruption');
            }
        });
        $remaining = 2;
        $fail = 'stars_tickets';
        $this->buy(4)->assertStatus(500);
        $this->assertSame(120, $this->class->rows('students')->sole()->balance);
        $this->assertSame(0, $this->class->rows('tickets')->count());
        $this->assertSame(0, $this->class->rows('transactions')->where('kind', 'ticket')->count());
        $this->buy(4)->assertOk()->assertJsonCount(4, 'tickets');
        $this->admin('prizes', ['kind' => 'stars', 'stars_amount' => 100, 'quantity' => 1])->assertOk();
        $this->at('16:00:00');
        $this->admin('start')->assertOk();
        $ticket = $this->current();
        $remaining = 1;
        $fail = 'stars_spins';
        $this->admin('spin', $ticket, 'digital')->assertStatus(500);
        $this->assertSame(1, $this->class->rows('wheel_prizes')->value('remaining_qty'));
        $this->assertSame(0, $this->class->rows('students')->sole()->balance);
        $this->assertSame(120, $this->class->rows('students')->sole()->total_earned_stars);
        $this->assertSame($ticket, $this->current());
        $this->admin('spin', $ticket, 'digital')->assertOk();
        $this->admin('shown', $ticket)->assertOk();
        $restock = ['kind' => 'stars', 'stars_amount' => 100, 'quantity' => 3, 'expected' => 0];
        $this->admin('prizes', $restock)->assertUnprocessable();
        $this->admin('prizes', $restock + ['reason' => 'Replenish'])->assertOk()->assertJsonPath('before', 0)->assertJsonPath('after', 3);
        $this->admin('prizes', $restock + ['reason' => 'Stale'])->assertConflict();
        $this->assertSame(1, $this->class->rows('wheel_prizes')->value('initial_qty'));
        $this->assertSame(3, $this->class->rows('wheel_prizes')->value('remaining_qty'));
        $preview = $this->admin('preview')->assertJsonPath('total', 90)->json() + ['confirmed' => 1];
        $remaining = 2;
        $fail = 'stars_transactions';
        $this->admin('finish', $preview, 'stop')->assertStatus(500);
        $this->assertNull($this->class->rows('spins')->sole()->claimed_at);
        $this->assertSame(100, $this->class->rows('students')->sole()->balance);
        $this->assertSame(0, $this->class->rows('tickets')->whereNotNull('refund_id')->count());
        $this->assertSame('live', $this->class->rows('wheel_events')->value('status'));
        $this->admin('finish', $preview, 'stop')->assertOk()->assertJsonPath('claimed_count', 1);
        $this->assertNotNull($this->class->rows('spins')->sole()->claimed_at);
        $this->assertSame(190, $this->class->rows('students')->sole()->balance);
        $this->assertSame(220, $this->class->rows('students')->sole()->total_earned_stars);
        $this->assertSame(3, $this->class->rows('transactions')->where('kind', 'ticket_return')->whereNotNull('origin_id')->count());
        $this->assertSame(1, $this->class->rows('notices')->where('kind', 'ticket_return')->count());
    }

    public function test_separate_event_settings_edit_one_window_and_reject_stale_forms(): void
    {
        $this->at('09:00:00');
        $data = ['version' => 2, 'name' => 'Winter settings', 'ticket_price' => 41, 'status' => 'scheduled',
            'opens_at' => '2026-12-21T12:00', 'closes_at' => '2026-12-21T14:00', 'wheel_starts_at' => '2026-12-21T17:00'];
        $this->admin('exchange', $data, 'edit')->assertOk()->assertJsonPath('version', 3)
            ->assertJsonPath('warning', 'Нагадування раніше відкриття. Його буде пропущено.');
        $this->admin('exchange', $data, 'edit')->assertOk()->assertJsonPath('version', 3);
        $this->admin('exchange', $data)->assertConflict();
        $this->assertSame(1, $this->class->rows('exchanges')->count());
        $this->assertSame(3, $this->class->rows('items')->where('channel', 'wheel')->count());
        foreach (['wheel', 'settings'] as $path) {
            $this->get(self::ROOT.'admin/'.$path)->assertOk()->assertSee('Winter settings')
                ->assertSee('2026-12-21T17:00')->assertSee('2026-12-21T14:00')->assertSee('2026-12-21 11:00');
        }
        $this->at('12:00:00');
        $this->admin('exchange', ['version' => 3] + $data)->assertConflict();
        $this->at('14:00:00');
        $this->mini('history')->assertOk();
        $this->assertSame(2, $this->class->rows('semesters')->count());
        $this->admin('start')->assertConflict();
        $this->at('17:00:00');
        $this->admin('start')->assertOk();
    }
}
