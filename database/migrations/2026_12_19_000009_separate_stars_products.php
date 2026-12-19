<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Validate before MySQL's implicit DDL commits. Recheck under locks before moving rows.
        $this->legacy();
        $sqlite = DB::getDriverName() === 'sqlite';
        $id = $sqlite ? 'INTEGER PRIMARY KEY AUTOINCREMENT' : 'BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY';
        $options = $sqlite ? '' : ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';

        if (! Schema::hasTable('stars_products')) {
            DB::statement(<<<SQL
                CREATE TABLE stars_products (
                    id {$id},
                    class_id BIGINT UNSIGNED NOT NULL,
                    name VARCHAR(255) NOT NULL,
                    quantity INT UNSIGNED NOT NULL CHECK (quantity >= 0),
                    value DECIMAL(8,2) NOT NULL,
                    image_path VARCHAR(255) NULL,
                    version INT UNSIGNED NOT NULL DEFAULT 1,
                    created_at DATETIME NULL,
                    updated_at DATETIME NULL,
                    UNIQUE (class_id, id),
                    FOREIGN KEY (class_id) REFERENCES stars_classes (class_id)
                ){$options}
                SQL);
        }
        if (! Schema::hasTable('stars_product_allocations')) {
            DB::statement(<<<SQL
                CREATE TABLE stars_product_allocations (
                    class_id BIGINT UNSIGNED NOT NULL,
                    event_id BIGINT UNSIGNED NOT NULL,
                    prize_id BIGINT UNSIGNED NOT NULL,
                    product_id BIGINT UNSIGNED NOT NULL,
                    quantity INT UNSIGNED NOT NULL CHECK (quantity >= 0),
                    PRIMARY KEY (class_id, event_id, prize_id),
                    UNIQUE (class_id, event_id, product_id),
                    FOREIGN KEY (class_id, event_id, prize_id) REFERENCES stars_wheel_prizes (class_id, event_id, id),
                    FOREIGN KEY (class_id, product_id) REFERENCES stars_products (class_id, id)
                ){$options}
                SQL);
        }

        DB::transaction(function () {
            $pairs = $this->legacy();
            foreach ($pairs as [$product, $prize]) {
                $fields = (array) $product;
                unset($fields['stars_event_id']);
                $fields['image_path'] = $this->copyImage($product);
                DB::table('stars_products')->insert(['class_id' => $prize->class_id] + $fields);
                DB::table('stars_product_allocations')->insert([
                    'class_id' => $prize->class_id, 'event_id' => $prize->event_id,
                    'prize_id' => $prize->id, 'product_id' => $product->id, 'quantity' => $product->quantity,
                ]);
                // Old keys used the ID of the camp template, not the dedicated copy.
                DB::table('stars_wheel_prizes')->where('id', $prize->id)->update(['prize_key' => "moving/$prize->id"]);
            }
            foreach ($pairs as [$product, $prize]) {
                DB::table('stars_wheel_prizes')->where('id', $prize->id)->update(['prize_key' => "physical/$product->id"]);
                $moved = DB::table('products')->where('id', $product->id)->where('stars_event_id', $prize->event_id)->delete();
                if ($moved !== 1) {
                    throw new RuntimeException('Stars stock changed during migration.');
                }
            }
        });
    }

    private function legacy(): array
    {
        $copies = DB::table('products')->whereNotNull('stars_event_id')->lockForUpdate()->get()->keyBy('id');
        $prizes = DB::table('stars_wheel_prizes')->where('kind', 'physical')->lockForUpdate()->get();
        $pairs = [];
        foreach ($prizes as $prize) {
            $copy = $copies->pull($prize->native_prize_key);
            if (! $copy || (string) $copy->id !== (string) $prize->native_prize_key
                || $copy->stars_event_id !== $prize->event_id || $copy->quantity < 0
                || ! DB::table('stars_wheel_events')->where('class_id', $prize->class_id)->where('id', $prize->event_id)->exists()) {
                throw new RuntimeException("Ambiguous Stars ownership for prize $prize->id. Reconcile before migration.");
            }
            $pairs[] = [$copy, $prize];
        }
        if ($copies->isNotEmpty()) {
            throw new RuntimeException('Unmatched Stars products: '.$copies->keys()->implode(', '));
        }

        return $pairs;
    }

    private function copyImage(object $product): ?string
    {
        $path = $product->image_path;
        if (! $path || $path === 'assets/images/file-preview.svg') {
            return $path;
        }
        if (! preg_match('~^fort/images/products/[\w-]+\.(png|jpe?g|webp)$~iD', $path, $match)
            || ! is_file(public_path($path))) {
            throw new RuntimeException("Check image for Stars product $product->id before migration.");
        }
        $source = public_path($path);
        $hash = hash_file('sha256', $source);
        $target = "assets/stars/products/$hash.".strtolower($match[1]);
        File::ensureDirectoryExists(dirname(public_path($target)));
        if (! is_file(public_path($target))) {
            File::copy($source, public_path($target));
        }
        if (hash_file('sha256', public_path($target)) !== $hash) {
            throw new RuntimeException("Failed to copy Stars image $product->id.");
        }

        return $target;
    }

    public function down(): void
    {
        if (DB::table('stars_products')->exists()) {
            throw new RuntimeException('Preserve Stars stock. Restore a verified backup instead.');
        }
        Schema::drop('stars_product_allocations');
        Schema::drop('stars_products');
    }
};
