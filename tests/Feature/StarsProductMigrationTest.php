<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

final class StarsProductMigrationTest extends TestCase
{
    public function test_matching_camp_id_does_not_share_stock_or_image(): void
    {
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
        $this->artisan('migrate')->assertSuccessful();
        config(['stars.enabled' => true, 'stars.outbound' => false]);
        DB::table('products')->insert(['id' => 1, 'name' => 'Camp', 'quantity' => 7, 'value' => 5]);
        $camp = DB::table('products')->sole();
        $public = public_path();
        $temp = storage_path('framework/testing/stars-'.bin2hex(random_bytes(8)));
        try {
            $file = new \Illuminate\Http\UploadedFile(public_path('fort/images/products/31.png'), 'sample.png', 'image/png', null, true);
            $this->app->usePublicPath($temp);
            $url = 'https://localhost/stars/admin/wheel/products';
            $this->withSession(['admin_logged_in' => true])->post($url, [
                'name' => 'Stars', 'quantity' => 2, 'value' => 12, 'image' => $file, 'action_key' => 'create-with-image',
            ])->assertRedirect($url);
            $item = DB::table('stars_products')->sole();
            $this->assertSame($camp->id, $item->id);
            $this->assertStringStartsWith('assets/stars/products/', $item->image_path);
            $this->assertFileEquals($file->getRealPath(), public_path($item->image_path));
            $this->putJson($url.'/1', [
                'name' => 'Stars 2', 'quantity' => 6, 'value' => 9, 'version' => 1, 'action_key' => 'edit',
            ])->assertOk();
            $this->assertEquals($camp, DB::table('products')->sole());
            $this->patch('/products/1/quick-update', ['quantity' => 4, 'value' => 5])->assertRedirect();
            $this->assertSame(4, DB::table('products')->value('quantity'));
            $this->assertSame(6, DB::table('stars_products')->value('quantity'));
        } finally {
            $this->app->usePublicPath($public);
            File::deleteDirectory($temp);
        }
    }

    public function test_only_unambiguously_matched_event_copies_move_with_their_images(): void
    {
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
        $this->artisan('migrate')->assertSuccessful();
        $move = require database_path('migrations/2026_12_19_000009_separate_stars_products.php');
        $retire = require database_path('migrations/2026_12_19_000010_retire_stars_event_marker.php');
        $retire->down();
        $move->down();

        $event = DB::table('stars_wheel_events')->sole();
        $stock = DB::table('products');
        $source = ['name' => 'Camp only', 'value' => 12, 'quantity' => 15, 'image_path' => 'fort/images/products/31.png'];
        $stock->insert(['id' => 31] + $source);
        $original = DB::table('products')->find(31);
        $copy = ['id' => 47, 'stars_event_id' => $event->id, 'quantity' => 2] + $source;
        $stock->insert($copy);
        try {
            $move->up();
            $this->fail('Unmatched copy accepted');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('Unmatched Stars products', $e->getMessage());
        }
        $prize = DB::table('stars_wheel_prizes')->insertGetId([
            'class_id' => $event->class_id, 'event_id' => $event->id, 'prize_key' => 'physical/31',
            'label' => 'Gift', 'kind' => 'physical', 'native_prize_key' => '31', 'initial_qty' => 5,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        try {
            $move->up();
            $this->fail('Camp product accepted');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('Ambiguous Stars ownership', $e->getMessage());
        }
        $this->assertFalse(Schema::hasTable('stars_products'));
        $this->assertSame(2, $stock->count());
        DB::table('stars_wheel_prizes')->where('id', $prize)->update(['native_prize_key' => '47']);
        $public = public_path();
        $temp = storage_path('framework/testing/stars-'.bin2hex(random_bytes(8)));
        try {
            File::ensureDirectoryExists($temp.'/fort/images/products');
            File::copy(public_path($source['image_path']), $temp.'/'.$source['image_path']);
            $this->app->usePublicPath($temp);
            $move->up();
            $retire->up();
            $this->assertFalse(Schema::hasColumn('products', 'stars_event_id'));
            unset($original->stars_event_id);
            $this->assertEquals($original, $stock->sole());
            $product = DB::table('stars_products')->sole();
            $this->assertSame(47, $product->id);
            $this->assertSame(2, $product->quantity);
            $this->assertStringStartsWith('assets/stars/products/', $product->image_path);
            $this->assertFileEquals(public_path($source['image_path']), public_path($product->image_path));
            $this->assertDatabaseHas('stars_wheel_prizes', ['id' => $prize, 'prize_key' => 'physical/47', 'initial_qty' => 5]);
            $this->assertDatabaseHas('stars_product_allocations', ['prize_id' => $prize, 'product_id' => 47, 'quantity' => 2]);
            $this->assertEmpty(DB::select('PRAGMA foreign_key_check'));
            $this->expectException(\RuntimeException::class);
            $this->expectExceptionMessage('Cannot revert');
            $retire->down();
        } finally {
            $this->app->usePublicPath($public);
            File::deleteDirectory($temp);
        }
    }
}
