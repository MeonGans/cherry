<?php

namespace Tests\Feature;

use App\Models\Stars\SchoolClass;
use App\Services\Stars\ClassAccess;
use App\Services\Stars\Design\Classmates;
use App\Services\Stars\StarsClock;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\StarsWheelFixture;
use Tests\TestCase;

final class StarsDesignTest extends TestCase
{
    private const ROOT = 'https://localhost/stars/';

    private SchoolClass $class;

    private int $id;

    private string $token;

    private ?string $sandbox = null;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        config(['stars.enabled' => true, 'stars.students' => true, 'stars.outbound' => false, 'stars.bot' => '7g',
            'stars.teacher' => 1, 'stars.token' => 'synthetic', 'app.url' => 'https://localhost']);
        $this->at('20 12:00');
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
        $this->artisan('migrate')->assertSuccessful();
        $this->class = ClassAccess::current();
        $this->class->rows('human_terms')->update(['published_at' => now('UTC')]);
        [$this->id, $this->token] = StarsWheelFixture::student($this->class, 1);
        $this->class->rows('students')->where('id', $this->id)->update(['display_name' => ' Коваль   Анна-Марія ']);
        $this->sandbox = storage_path('framework/testing/orbit-'.Str::uuid());
        File::ensureDirectoryExists($this->sandbox.'/assets/stars');
        foreach (glob(public_path('assets/stars/*.svg')) as $svg) {
            copy($svg, $this->sandbox.'/assets/stars/'.basename($svg));
        }
        $this->app->usePublicPath($this->sandbox);
    }

    protected function tearDown(): void
    {
        if ($this->sandbox) {
            File::deleteDirectory($this->sandbox);
        }
        parent::tearDown();
    }

    private function at(string $time): void
    {
        $this->travelTo(CarbonImmutable::parse("2026-12-$time", StarsClock::kyiv()));
    }

    private function api(string $path, ?array $data = null, ?string $key = null, ?string $token = null)
    {
        return $this->json($data === null ? 'GET' : 'POST', self::ROOT.'mini/'.$path, $data ?? [], [
            'Authorization' => 'Bearer '.($token ?? $this->token), 'Idempotency-Key' => $key ?? (string) Str::uuid(),
        ]);
    }

    private function admin(string $path, array $data, string $verb = 'POST')
    {
        return $this->withSession(['admin_logged_in' => true])->json($verb, self::ROOT.'admin/'.$path, $data,
            ['Idempotency-Key' => (string) Str::uuid()]);
    }

    private function credit(int $amount): void
    {
        $this->admin('ledger/grants', ['students' => [$this->id], 'amount' => $amount, 'note' => 'Проєкт', 'confirmed' => 1])->assertOk();
    }

    private function upload(string $path): UploadedFile
    {
        return new UploadedFile(base_path('docs/Stars_Design_Release_1.0/assets/'.$path), basename($path), null, null, true);
    }

    public function test_import_map_repeat_preserves_teacher_edits_and_rollback(): void
    {
        $this->credit(64);
        $this->api('profile')->assertOk();
        $old = $this->class->rows('items')->pluck('asset_path', 'sku');
        $before = $this->class->rows('inventory')->get();
        $this->artisan('stars:design --dry-run')->expectsOutputToContain('change=43 preserved=0 drafts=0 skipped=0 covers=4')->assertSuccessful();
        $this->assertEquals($old, $this->class->rows('items')->pluck('asset_path', 'sku'));
        $this->assertSame([], File::directories($this->sandbox.'/assets/stars'));
        $this->artisan('stars:design --apply')->assertSuccessful();
        $profile = $this->api('profile')->assertOk()->assertJsonCount(40, 'items')->assertJsonCount(4, 'collections')->json();
        $this->assertCount(12, array_filter($profile['items'], fn ($i) => $i['owned']));
        $this->assertCount(28, array_filter($profile['items'], fn ($i) => $i['selling']));
        $bySku = collect($profile['items'])->keyBy('sku');
        $this->assertSame('mars', $bySku['orbit/background/1']['effect_key']);
        foreach (['orbit/frame/0' => 'frame_04_saturn', 'forest/frame/0' => 'frame_06_fern'] as $sku => $frame) {
            $this->assertFileEquals(base_path("docs/Stars_Design_Release_1.0/assets/frames/$frame.png"), public_path(ltrim($bySku[$sku]['asset'], '/')));
        }
        foreach (['orbit' => 0, 'forest' => 0, 'neon' => 1, 'sea' => 1] as $code => $hero) {
            $c = collect($profile['collections'])->firstWhere('code', $code);
            $this->assertSame(7, $c['count']);
            $this->assertSame($bySku["$code/avatar/$hero"]['asset'], $c['cover']['avatar']);
            $this->assertSame($bySku["$code/background/0"]['asset'], $c['cover']['background']);
        }
        foreach (['orbit/avatar/1' => '08', 'sea/avatar/1' => '17'] as $sku => $n) {
            $this->assertFileEquals(base_path("docs/Stars_Design_Release_1.0/assets/avatars/avatar_$n.png"), public_path(ltrim($bySku[$sku]['asset'], '/')));
        }
        $wheel = $this->class->rows('items')->where('channel', 'wheel')->get();
        $this->assertCount(3, $wheel);
        $this->assertFileEquals(base_path('docs/Stars_Design_Release_1.0/assets/avatars/avatar_19.png'), public_path($wheel->firstWhere('slot', 'avatar')->asset_path));
        $set = $this->class->rows('collections')->where('code', 'sea')->first();
        $this->admin('shop/collections', [
            'id' => $set->id, 'design_version' => $set->design_version, 'name' => 'Океан', 'kind' => 'permanent', 'is_active' => 1,
            'cover_background_item_id' => $bySku['sea/background/1']['item_id'], 'cover_avatar_item_id' => $bySku['sea/avatar/0']['item_id'],
        ])->assertOk();
        $this->admin('shop/prices/'.$bySku['orbit/avatar/0']['item_id'], ['version' => 1, 'price' => 23])->assertOk();
        $this->artisan('stars:design --apply')->expectsOutputToContain('change=0 preserved=43 drafts=0 skipped=0 covers=0')->assertSuccessful();
        $this->assertSame(48, $this->class->rows('design_changes')->count());
        $this->assertSame(43, $this->class->rows('items')->count());
        $this->artisan('stars:design --rollback --apply')->expectsOutputToContain('restore=46')->assertSuccessful();
        $this->assertSame($bySku['sea/avatar/0']['item_id'], $this->class->rows('collections')->find($set->id)->cover_avatar_item_id);
        $this->assertEquals($old, $this->class->rows('items')->pluck('asset_path', 'sku'));
        $this->assertSame(23, $this->class->rows('items')->where('sku', 'orbit/avatar/0')->value('base_price'));
        $this->assertEquals($before, $this->class->rows('inventory')->get());
        $this->assertSame(1, $this->class->rows('profile_changes')->count());
        $this->assertSame(64, $this->class->rows('transactions')->sole()->delta);
    }

    public function test_ambiguous_sku_is_listed_and_not_recreated(): void
    {
        $items = $this->class->rows('items')->where('sku', 'sea/avatar/1');
        $path = (clone $items)->value('asset_path');
        $items->update(['sku' => 'custom-unknown']);
        $this->artisan('stars:design --apply --create-missing')->expectsOutputToContain('avatar_17 → sea/avatar/1 · SKIP ambiguous')->assertFailed();
        $this->assertSame($path, $this->class->rows('items')->where('sku', 'custom-unknown')->value('asset_path'));
        $this->assertSame(43, $this->class->rows('items')->count());
    }

    public function test_dry_runs_report_incompatible_collections_and_unavailable_originals(): void
    {
        $set = $this->class->rows('collections')->where('code', 'sea');
        (clone $set)->update(['kind' => 'achievement']);
        $this->artisan('stars:design --dry-run')->expectsOutputToContain('skipped=7 covers=3')->assertFailed();
        $set->update(['kind' => 'permanent']);
        $item = $this->class->rows('items')->where('sku', 'sea/avatar/1');
        $original = (clone $item)->value('asset_path');
        $this->artisan('stars:design --apply')->assertSuccessful();
        $bound = (clone $item)->value('asset_path');
        $this->assertNotSame($original, $bound);
        File::move(public_path($original), public_path($original.'.missing'));
        $this->artisan('stars:design --rollback --dry-run')->expectsOutputToContain('restore=46 skipped=1')->assertFailed();
        $this->assertSame($bound, $item->value('asset_path'));
        $this->assertSame(47, $this->class->rows('design_changes')->count());
    }

    public function test_classmates_are_read_only_and_limited_to_active_class_members(): void
    {
        [$id, $other] = StarsWheelFixture::student($this->class, 2);
        $this->class->rows('students')->where('id', $id)->update(['display_name' => 'Ткач   Анна-Марія']);
        $this->api('profile')->assertOk();
        $this->api('profile', token: $other)->assertOk();
        $this->api('me')->assertJsonPath('first_name', 'Анна-Марія');
        $this->getJson(self::ROOT.'mini/classmates')->assertUnauthorized();
        $this->api('classmates?class_id=1')->assertNotFound();
        $this->api('classmates', token: str_repeat('0', 64))->assertUnauthorized();
        $this->getJson(self::ROOT.'admin/shop', ['Authorization' => 'Bearer '.$other])->assertForbidden();
        $before = [];
        foreach (['students', 'inventory', 'profile_changes', 'actions', 'transactions', 'notices'] as $table) {
            $before[$table] = $this->class->rows($table)->get();
        }
        $list = $this->api('classmates')->assertOk()->assertHeader('Cache-Control', 'no-store, private')->assertJsonCount(1, 'members')->json();
        $this->assertSame(['class', 'members'], array_keys($list));
        $member = $list['members'][0];
        $this->assertSame(['key', 'name', 'avatar'], array_keys($member));
        $this->assertSame('Анна-Марія Т.', $member['name']);
        $path = 'classmates/'.$member['key'];
        $guest = $this->api($path)->assertOk()->json();
        $this->assertSame(['name', 'avatar', 'frame', 'background', 'effect_key'], array_keys($guest));
        $this->api('profile/preview', token: $other)->assertExactJson($guest);
        $this->api($path, token: $other)->assertNotFound();
        $this->api('classmates/'.str_repeat('0', 64))->assertNotFound();
        foreach ($before as $table => $rows) {
            $this->assertEquals($rows, $this->class->rows($table)->get());
        }
        $foreign = $this->class->replicate();
        $foreign->forceFill(['bot_key' => 'other', 'code' => 'other'])->save();
        [$foreignId, $foreignToken] = StarsWheelFixture::student($foreign, 3);
        $this->api('classmates', token: $foreignToken)->assertUnauthorized();
        $this->api('classmates/'.Classmates::key($foreign, $foreignId, 'guest/'.$this->id))->assertNotFound();
        $this->class->rows('students')->where('id', $id)->update(['display_name' => 'Козак Анна-Марія']);
        $this->api($path)->assertJsonPath('name', 'Alias 2');
        $this->class->rows('students')->where('id', $id)->update(['display_name' => 'Складне ім’я учня']);
        $this->api($path)->assertJsonPath('name', 'Однокласник');
        $this->class->rows('students')->where('id', $id)->update(['is_active' => 0]);
        $this->api($path)->assertNotFound()->assertJsonPath('message', 'Запис недоступний.');
        $this->class->rows('students')->where('id', $id)->update(['is_active' => 1]);
        $this->class->rows('memberships')->where('student_id', $id)->update(['left_at' => now()]);
        $this->api($path)->assertNotFound();
        $this->api('classmates')->assertJsonCount(0, 'members');
    }

    public function test_hidden_owned_item_and_collection_stay_in_inventory_but_cannot_be_purchased(): void
    {
        $item = $this->class->rows('items')->where('sku', 'orbit/avatar/0')->first();
        $this->credit(1);
        $profile = $this->api('profile')->assertOk()->json();
        $offer = collect($profile['items'])->firstWhere('item_id', $item->id);
        $basket = ['items' => [array_intersect_key($offer, ['item_id' => true, 'quote' => true])], 'total' => $offer['paid_price']];
        $this->api('shop', $basket + ['balance' => 1])->assertConflict();
        $this->credit(60);
        $result = $this->api('shop', $basket + ['balance' => 61], 'purchase')->assertOk()->json();
        $this->api('shop', $basket + ['balance' => 61], 'purchase')->assertExactJson($result);
        $this->assertSame(1, $this->class->rows('order_lines')->count());
        $this->api('profile/preview')->assertJsonMissing(['avatar' => $offer['asset']]);
        $this->api('profile', ['version' => $profile['version'], 'avatar' => $item->id] + $profile['slots'])->assertOk();
        $data = ['id' => $item->id, 'design_version' => 1, 'price_version' => 1, 'name' => 'Космос', 'slot' => 'avatar',
            'collection_id' => $item->collection_id, 'channel' => 'shop', 'base_price' => 22, 'is_active' => 0, 'effect_key' => 'none'];
        $this->admin('shop/items', ['slot' => 'frame'] + $data)->assertUnprocessable();
        $this->admin('shop/items', ['collection_id' => 9999] + $data)->assertNotFound();
        $this->admin('shop/items', $data)->assertOk();
        $mine = collect($this->api('profile')->json('items'))->firstWhere('item_id', $item->id);
        $this->assertTrue($mine['owned']);
        $this->assertFalse($mine['selling']);
        $this->api('profile/preview')->assertJsonPath('avatar', $offer['asset']);
        $set = ['id' => $item->collection_id, 'kind' => 'permanent', 'is_active' => 0, 'name' => 'Орбіта', 'design_version' => 1];
        $this->admin('shop/collections', $set)->assertOk();
        $this->api('profile')->assertJsonCount(3, 'collections');
        [, $other] = StarsWheelFixture::student($this->class, 2);
        $this->api('profile', token: $other)->assertJsonMissing(['item_id' => $item->id]);
    }

    public function test_editor_upload_validation_replacement_and_versioned_welcome(): void
    {
        if (! function_exists('imagewebp')) {
            $this->markTestSkipped('GD with WebP required');
        }
        $set = ['name' => 'Нові', 'kind' => 'permanent', 'is_active' => 1, 'design_version' => 0];
        $id = $this->admin('shop/collections', $set)->assertOk()->json('id');
        $this->get(self::ROOT.'admin/settings/appearance')->assertOk()->assertSee('Переглянути')->assertSee(\App\Services\Stars\Release::LABEL);
        $data = ['design_version' => 0, 'price_version' => 0, 'name' => 'Герой', 'slot' => 'avatar',
            'collection_id' => $id, 'channel' => 'shop', 'base_price' => 20, 'is_active' => 1, 'effect_key' => 'none'];
        $this->admin('shop/items', $data)->assertUnprocessable();
        $this->admin('shop/items', $data + ['artwork' => UploadedFile::fake()->createWithContent('bad.svg', '<svg/>')])->assertUnprocessable();
        $this->admin('shop/items', $data + ['artwork' => $this->upload('ui/game_minds.png')])->assertUnprocessable()
            ->assertJsonPath('message', 'Отримано 256 × 256. Потрібно 512 × 512.');
        $this->admin('shop/items', ['slot' => 'frame', 'artwork' => $this->upload('avatars/avatar_08.png')] + $data)->assertUnprocessable();
        $item = $this->admin('shop/items', $data + ['artwork' => $this->upload('avatars/avatar_08.png')])->assertOk()->json('id');
        $old = $this->class->rows('items')->find($item);
        $edit = ['id' => $item, 'design_version' => 1, 'price_version' => 1] + $data;
        $this->admin('shop/items', $edit + ['artwork' => $this->upload('avatars/avatar_17.png')])->assertOk();
        $updated = $this->class->rows('items')->find($item);
        $this->assertNotSame($old->asset_path, $updated->asset_path);
        $this->assertFileExists(public_path($old->asset_path));
        $this->admin('shop/items', $edit)->assertConflict();
        $this->admin('shop/items', ['design_version' => 2, 'restore_graphic' => 1] + $edit)->assertOk();
        $this->assertSame($old->asset_path, $this->class->rows('items')->find($item)->asset_path);
        $cover = ['id' => $id, 'design_version' => 1, 'cover_avatar_item_id' => $item,
            'cover_background_item_id' => $this->class->rows('items')->where('slot', 'background')->value('id')] + $set;
        $this->admin('shop/collections', $cover)->assertUnprocessable();
        $path = 'settings/appearance';
        $this->api('me')->assertJsonPath('appearance.theme', 'night');
        $this->admin($path, ['version' => 0, 'theme_key' => 'day', 'welcome_enabled' => 1, 'welcome_title' => '{name}',
            'artwork' => $this->upload('backgrounds/bg_05_mars.webp'), 'ends_at' => '2026-12-20T12:01'])->assertOk();
        $this->api('me')->assertJsonPath('appearance.theme', 'day')->assertJsonPath('appearance.welcome.title', 'Анна-Марія');
        $this->at('20 12:01');
        $this->api('me')->assertJsonPath('appearance.welcome', null);
        $this->admin($path, ['version' => 1, 'restore' => 1])->assertOk()->assertJsonPath('version', 2);
        $this->api('me')->assertJsonPath('appearance.theme', 'night');
        $this->assertSame(2, $this->class->rows('appearances')->count());
    }

    public function test_combo_exchange_deadline_and_incomplete_chest(): void
    {
        $this->credit(100);
        $this->admin('shop/weeks', ['week_start' => '2026-12-21', 'multiplier' => 2, 'game_mode' => 'active'])->assertOk();
        $class = $this->class;
        $event = $class->rows('wheel_events')->value('id');
        $items = $class->rows('items')->where('channel', 'wheel')->pluck('id')->all();
        $this->admin("wheel/events/$event/prizes", ['kind' => 'chest', 'quantity' => 1, 'items' => array_slice($items, 0, 2)], 'PUT')->assertUnprocessable();
        $class->rows('wheel_events')->update(['status' => 'planned']);
        $class->rows('exchanges')->update(['status' => 'scheduled']);
        $this->at('21 00:10');
        $this->api('profile')->assertStatus(503);
        $this->at('21 15:59:59');
        $this->api('profile')->assertJsonPath('game.promotion.multiplier', 2)->assertJsonPath('game.limit', 2);
        $offer = $this->api('tickets')->assertJsonPath('offer.available', 3)->json('offer');
        $order = ['quantity' => 2, 'ticket_price' => $offer['ticket_price'], 'version' => $offer['version']];
        $path = "exchanges/{$offer['id']}/tickets";
        $result = $this->api($path, $order, 'once')->assertOk()->json();
        $this->api($path, $order, 'once')->assertExactJson($result);
        $this->at('21 16:00');
        $this->api($path, ['quantity' => 1] + $order)->assertConflict();
        $this->api('tickets')->assertJsonPath('offer', null)->assertJsonPath('pending.count', 2);
        $this->api('profile')->assertJsonPath('game.promotion.multiplier', 2)->assertJsonPath('balance', 40);
        $class->rows('wheel_events')->update(['status' => 'finished']);
        $this->api('tickets')->assertJsonPath('pending', null);
        $this->at('28 00:15');
        $this->api('profile')->assertJsonPath('game.promotion', null);
        Http::assertNothingSent();
    }
}
