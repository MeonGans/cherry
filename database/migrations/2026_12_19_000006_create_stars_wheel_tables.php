<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Keep the composite foreign keys, CHECKs and fixed-width binary digests on both test drivers.
        $sqlite = DB::getDriverName() === 'sqlite';
        $id = $sqlite ? 'INTEGER PRIMARY KEY AUTOINCREMENT' : 'BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY';
        $options = $sqlite ? '' : ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';

        DB::statement(<<<SQL
            CREATE TABLE `stars_collections` (
                `id` {$id},
                `class_id` BIGINT UNSIGNED NOT NULL,
                `code` VARCHAR(64) NOT NULL,
                `name` VARCHAR(120) NOT NULL,
                `kind` VARCHAR(24) NOT NULL,
                `cover_path` VARCHAR(255) NULL,
                `starts_at` DATETIME(6) NULL,
                `ends_at` DATETIME(6) NULL,
                `created_at` DATETIME(6) NOT NULL,
                `updated_at` DATETIME(6) NOT NULL,
                CONSTRAINT `uq_stars_19_1` UNIQUE (`class_id`, `id`),
                CONSTRAINT `uq_stars_19_2` UNIQUE (`class_id`, `code`),
                CONSTRAINT `fk_stars_19_1` FOREIGN KEY (`class_id`) REFERENCES `stars_classes` (`class_id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT `ck_stars_19_1` CHECK (kind IN ('starter', 'permanent', 'seasonal', 'wheel', 'achievement')),
                CONSTRAINT `ck_stars_19_2` CHECK (ends_at IS NULL OR starts_at IS NULL OR starts_at < ends_at)
            ){$options}
            SQL);
        DB::statement('CREATE INDEX `ix_stars_19_1` ON `stars_collections` (`class_id`, `kind`, `starts_at`, `ends_at`)');

        DB::statement(<<<SQL
            CREATE TABLE `stars_items` (
                `id` {$id},
                `class_id` BIGINT UNSIGNED NOT NULL,
                `collection_id` BIGINT UNSIGNED NOT NULL,
                `sku` VARCHAR(80) NOT NULL,
                `name` VARCHAR(120) NOT NULL,
                `slot` VARCHAR(16) NOT NULL,
                `channel` VARCHAR(16) NOT NULL,
                `asset_path` VARCHAR(255) NULL,
                `base_price` INT UNSIGNED NULL,
                `is_active` TINYINT UNSIGNED NOT NULL DEFAULT 1,
                `price_version` INT UNSIGNED NOT NULL DEFAULT 1,
                `created_at` DATETIME(6) NOT NULL,
                `updated_at` DATETIME(6) NOT NULL,
                CONSTRAINT `uq_stars_channel` UNIQUE (`class_id`, `id`, `channel`),
                CONSTRAINT `uq_stars_20_1` UNIQUE (`class_id`, `id`),
                CONSTRAINT `uq_stars_20_2` UNIQUE (`class_id`, `sku`),
                CONSTRAINT `fk_stars_20_1` FOREIGN KEY (`class_id`) REFERENCES `stars_classes` (`class_id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT `fk_stars_20_2` FOREIGN KEY (`class_id`, `collection_id`) REFERENCES `stars_collections` (`class_id`, `id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT `ck_stars_20_1` CHECK (slot IN ('avatar', 'frame', 'background', 'title')),
                CONSTRAINT `ck_stars_20_2` CHECK (channel IN ('starter', 'shop', 'wheel', 'achievement')),
                CONSTRAINT `ck_stars_20_3` CHECK ((channel = 'shop' AND base_price IS NOT NULL AND base_price > 0) OR (channel = 'starter' AND base_price IS NOT NULL AND base_price = 0) OR (channel IN ('wheel','achievement') AND base_price IS NULL)),
                CONSTRAINT `ck_stars_20_4` CHECK (slot <> 'title' OR channel = 'achievement'),
                CONSTRAINT `ck_stars_20_5` CHECK (is_active IN (0, 1))
            ){$options}
            SQL);
        DB::statement('CREATE INDEX `ix_stars_20_1` ON `stars_items` (`class_id`, `channel`, `is_active`, `slot`)');
        DB::statement('CREATE INDEX `ix_stars_20_2` ON `stars_items` (`class_id`, `collection_id`, `slot`)');

        DB::statement(<<<SQL
            CREATE TABLE `stars_discounts` (
                `id` {$id},
                `class_id` BIGINT UNSIGNED NOT NULL,
                `item_channel` VARCHAR(16) NOT NULL DEFAULT 'shop' CHECK (item_channel = 'shop'),
                `item_id` BIGINT UNSIGNED NULL,
                `mode` VARCHAR(12) NOT NULL,
                `percent_off` TINYINT UNSIGNED NULL,
                `starts_at` DATETIME(6) NOT NULL,
                `ends_at` DATETIME(6) NOT NULL,
                `status` VARCHAR(12) NOT NULL,
                `action_id` BIGINT UNSIGNED NOT NULL,
                `created_at` DATETIME(6) NOT NULL,
                `updated_at` DATETIME(6) NOT NULL,
                CONSTRAINT `uq_stars_21_1` UNIQUE (`class_id`, `id`),
                CONSTRAINT `uq_stars_21_2` UNIQUE (`class_id`, `starts_at`),
                CONSTRAINT `uq_stars_21_3` UNIQUE (`class_id`, `action_id`),
                CONSTRAINT `fk_stars_21_1` FOREIGN KEY (`class_id`) REFERENCES `stars_classes` (`class_id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT `fk_stars_21_2` FOREIGN KEY (`class_id`, `item_id`, `item_channel`) REFERENCES `stars_items` (`class_id`, `id`, `channel`) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT `fk_stars_21_3` FOREIGN KEY (`class_id`, `action_id`) REFERENCES `stars_actions` (`class_id`, `id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT `ck_stars_21_1` CHECK (mode IN ('manual', 'random')),
                CONSTRAINT `ck_stars_21_2` CHECK (status IN ('scheduled', 'skipped', 'cancelled')),
                CONSTRAINT `ck_stars_21_3` CHECK (starts_at < ends_at),
                CONSTRAINT `ck_stars_21_4` CHECK ((status = 'skipped' AND item_id IS NULL AND percent_off IS NULL) OR (item_id IS NOT NULL AND percent_off IS NOT NULL AND percent_off IN (10,20,30)))
            ){$options}
            SQL);
        DB::statement('CREATE INDEX `ix_stars_21_1` ON `stars_discounts` (`class_id`, `status`, `starts_at`, `ends_at`)');
        DB::statement('CREATE INDEX `ix_stars_21_2` ON `stars_discounts` (`class_id`, `item_id`, `starts_at`)');

        DB::statement(<<<SQL
            CREATE TABLE `stars_order_lines` (
                `id` {$id},
                `class_id` BIGINT UNSIGNED NOT NULL,
                `student_id` BIGINT UNSIGNED NOT NULL,
                `transaction_id` BIGINT UNSIGNED NOT NULL,
                `item_channel` VARCHAR(16) NOT NULL DEFAULT 'shop' CHECK (item_channel = 'shop'),
                `item_id` BIGINT UNSIGNED NOT NULL,
                `discount_id` BIGINT UNSIGNED NULL,
                `base_price` INT UNSIGNED NOT NULL,
                `percent_off` TINYINT UNSIGNED NOT NULL,
                `paid_price` INT UNSIGNED NOT NULL,
                `refund_id` BIGINT UNSIGNED NULL,
                `created_at` DATETIME(6) NOT NULL,
                `updated_at` DATETIME(6) NOT NULL,
                CONSTRAINT `uq_stars_22_1` UNIQUE (`class_id`, `id`),
                CONSTRAINT `uq_stars_22_2` UNIQUE (`class_id`, `transaction_id`, `item_id`),
                CONSTRAINT `uq_stars_22_3` UNIQUE (`class_id`, `id`, `student_id`, `item_id`),
                CONSTRAINT `fk_stars_22_1` FOREIGN KEY (`class_id`) REFERENCES `stars_classes` (`class_id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT `fk_stars_22_2` FOREIGN KEY (`class_id`, `student_id`) REFERENCES `stars_memberships` (`class_id`, `student_id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT `fk_stars_22_3` FOREIGN KEY (`class_id`, `transaction_id`, `student_id`) REFERENCES `stars_transactions` (`class_id`, `id`, `student_id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT `fk_stars_22_4` FOREIGN KEY (`class_id`, `item_id`, `item_channel`) REFERENCES `stars_items` (`class_id`, `id`, `channel`) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT `fk_stars_22_5` FOREIGN KEY (`class_id`, `discount_id`) REFERENCES `stars_discounts` (`class_id`, `id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT `fk_stars_22_6` FOREIGN KEY (`class_id`, `refund_id`, `student_id`) REFERENCES `stars_transactions` (`class_id`, `id`, `student_id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT `ck_stars_22_1` CHECK (percent_off IN (0,10,20,30)),
                CONSTRAINT `ck_stars_22_2` CHECK (paid_price > 0 AND paid_price <= base_price)
            ){$options}
            SQL);
        DB::statement('CREATE INDEX `ix_stars_22_1` ON `stars_order_lines` (`class_id`, `student_id`, `item_id`)');
        DB::statement('CREATE INDEX `ix_stars_22_2` ON `stars_order_lines` (`class_id`, `refund_id`, `student_id`)');
        DB::statement('CREATE INDEX `ix_stars_22_3` ON `stars_order_lines` (`class_id`, `transaction_id`, `student_id`)');
        DB::statement('CREATE INDEX `ix_stars_22_4` ON `stars_order_lines` (`class_id`, `item_id`)');
        DB::statement('CREATE INDEX `ix_stars_22_5` ON `stars_order_lines` (`class_id`, `discount_id`)');

        DB::statement(<<<SQL
            CREATE TABLE `stars_wheel_prizes` (
                `id` {$id},
                `class_id` BIGINT UNSIGNED NOT NULL,
                `event_id` BIGINT UNSIGNED NOT NULL,
                `prize_key` VARCHAR(96) NOT NULL,
                `kind` VARCHAR(16) NOT NULL,
                `stars_amount` SMALLINT UNSIGNED NULL,
                `native_prize_key` VARCHAR(100) NULL,
                `label` VARCHAR(160) NOT NULL,
                `initial_qty` INT UNSIGNED NOT NULL,
                `remaining_qty` INT UNSIGNED NULL,
                `is_enabled` TINYINT UNSIGNED NOT NULL DEFAULT 1,
                `created_at` DATETIME(6) NOT NULL,
                `updated_at` DATETIME(6) NOT NULL,
                CONSTRAINT `uq_stars_23_1` UNIQUE (`class_id`, `id`),
                CONSTRAINT `uq_stars_23_2` UNIQUE (`class_id`, `event_id`, `prize_key`),
                CONSTRAINT `uq_stars_23_3` UNIQUE (`class_id`, `event_id`, `native_prize_key`),
                CONSTRAINT `uq_stars_23_4` UNIQUE (`class_id`, `event_id`, `id`),
                CONSTRAINT `fk_stars_23_1` FOREIGN KEY (`class_id`) REFERENCES `stars_classes` (`class_id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT `fk_stars_23_2` FOREIGN KEY (`class_id`, `event_id`) REFERENCES `stars_wheel_events` (`class_id`, `id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT `ck_stars_23_1` CHECK (kind IN ('physical', 'stars', 'chest')),
                CONSTRAINT `ck_stars_23_2` CHECK ((kind = 'stars' AND stars_amount IS NOT NULL AND stars_amount IN (30,50,100)) OR (kind <> 'stars' AND stars_amount IS NULL)),
                CONSTRAINT `ck_stars_23_3` CHECK (remaining_qty IS NULL OR remaining_qty >= 0),
                CONSTRAINT `ck_stars_23_4` CHECK ((kind = 'physical' AND native_prize_key IS NOT NULL AND remaining_qty IS NULL) OR (kind <> 'physical' AND native_prize_key IS NULL AND remaining_qty IS NOT NULL)),
                CONSTRAINT `ck_stars_23_5` CHECK (is_enabled IN (0, 1))
            ){$options}
            SQL);
        DB::statement('CREATE INDEX `ix_stars_23_1` ON `stars_wheel_prizes` (`class_id`, `event_id`, `is_enabled`)');

        DB::statement(<<<SQL
            CREATE TABLE `stars_chest_items` (
                `id` {$id},
                `class_id` BIGINT UNSIGNED NOT NULL,
                `event_id` BIGINT UNSIGNED NOT NULL,
                `prize_id` BIGINT UNSIGNED NOT NULL,
                `item_id` BIGINT UNSIGNED NOT NULL,
                `created_at` DATETIME(6) NOT NULL,
                CONSTRAINT `uq_stars_24_1` UNIQUE (`class_id`, `id`),
                CONSTRAINT `uq_stars_24_2` UNIQUE (`class_id`, `event_id`, `prize_id`, `item_id`),
                CONSTRAINT `fk_stars_24_1` FOREIGN KEY (`class_id`) REFERENCES `stars_classes` (`class_id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT `fk_stars_24_2` FOREIGN KEY (`class_id`, `event_id`, `prize_id`) REFERENCES `stars_wheel_prizes` (`class_id`, `event_id`, `id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT `fk_stars_24_3` FOREIGN KEY (`class_id`, `item_id`) REFERENCES `stars_items` (`class_id`, `id`) ON DELETE RESTRICT ON UPDATE RESTRICT
            ){$options}
            SQL);
        DB::statement('CREATE INDEX `ix_stars_24_1` ON `stars_chest_items` (`class_id`, `item_id`)');

        DB::statement(<<<SQL
            CREATE TABLE `stars_tickets` (
                `id` {$id},
                `class_id` BIGINT UNSIGNED NOT NULL,
                `event_id` BIGINT UNSIGNED NOT NULL,
                `student_id` BIGINT UNSIGNED NOT NULL,
                `transaction_id` BIGINT UNSIGNED NOT NULL,
                `batch_no` INT UNSIGNED NOT NULL,
                `ticket_no` INT UNSIGNED NOT NULL,
                `paid_price` INT UNSIGNED NOT NULL,
                `status` VARCHAR(16) NOT NULL,
                `draw_order` INT UNSIGNED NULL,
                `refund_id` BIGINT UNSIGNED NULL,
                `purchased_at` DATETIME(6) NOT NULL,
                `created_at` DATETIME(6) NOT NULL,
                `updated_at` DATETIME(6) NOT NULL,
                CONSTRAINT `uq_stars_25_1` UNIQUE (`class_id`, `id`),
                CONSTRAINT `uq_stars_25_2` UNIQUE (`class_id`, `event_id`, `ticket_no`),
                CONSTRAINT `uq_stars_25_3` UNIQUE (`class_id`, `event_id`, `draw_order`),
                CONSTRAINT `uq_stars_25_4` UNIQUE (`class_id`, `transaction_id`, `batch_no`),
                CONSTRAINT `uq_stars_25_5` UNIQUE (`class_id`, `event_id`, `id`, `student_id`),
                CONSTRAINT `uq_stars_25_6` UNIQUE (`class_id`, `refund_id`),
                CONSTRAINT `fk_stars_25_1` FOREIGN KEY (`class_id`) REFERENCES `stars_classes` (`class_id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT `fk_stars_25_2` FOREIGN KEY (`class_id`, `event_id`) REFERENCES `stars_wheel_events` (`class_id`, `id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT `fk_stars_25_3` FOREIGN KEY (`class_id`, `student_id`) REFERENCES `stars_memberships` (`class_id`, `student_id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT `fk_stars_25_4` FOREIGN KEY (`class_id`, `transaction_id`, `student_id`) REFERENCES `stars_transactions` (`class_id`, `id`, `student_id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT `fk_stars_25_5` FOREIGN KEY (`class_id`, `refund_id`, `student_id`) REFERENCES `stars_transactions` (`class_id`, `id`, `student_id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT `ck_stars_25_1` CHECK (paid_price > 0 AND batch_no > 0 AND ticket_no > 0),
                CONSTRAINT `ck_stars_25_2` CHECK (status IN ('issued', 'current', 'next', 'skipped', 'used', 'voided', 'refunded')),
                CONSTRAINT `ck_stars_25_3` CHECK ((status IN ('voided','refunded') AND refund_id IS NOT NULL) OR (status NOT IN ('voided','refunded') AND refund_id IS NULL))
            ){$options}
            SQL);
        DB::statement('CREATE INDEX `ix_stars_25_1` ON `stars_tickets` (`class_id`, `student_id`, `event_id`, `status`)');
        DB::statement('CREATE INDEX `ix_stars_25_2` ON `stars_tickets` (`class_id`, `event_id`, `status`, `draw_order`)');
        DB::statement('CREATE INDEX `ix_stars_25_3` ON `stars_tickets` (`class_id`, `transaction_id`, `student_id`)');
        DB::statement('CREATE INDEX `ix_stars_25_4` ON `stars_tickets` (`class_id`, `refund_id`, `student_id`)');

        DB::statement(<<<SQL
            CREATE TABLE `stars_spins` (
                `id` {$id},
                `class_id` BIGINT UNSIGNED NOT NULL,
                `event_id` BIGINT UNSIGNED NOT NULL,
                `ticket_id` BIGINT UNSIGNED NOT NULL,
                `student_id` BIGINT UNSIGNED NOT NULL,
                `prize_id` BIGINT UNSIGNED NOT NULL,
                `item_id` BIGINT UNSIGNED NULL,
                `transaction_id` BIGINT UNSIGNED NULL,
                `action_id` BIGINT UNSIGNED NOT NULL,
                `result_json` JSON NOT NULL,
                `decided_at` DATETIME(6) NOT NULL,
                `shown_at` DATETIME(6) NULL,
                `claimed_at` DATETIME(6) NULL,
                `claim_action_id` BIGINT UNSIGNED NULL,
                `created_at` DATETIME(6) NOT NULL,
                `updated_at` DATETIME(6) NOT NULL,
                CONSTRAINT `uq_stars_26_1` UNIQUE (`class_id`, `id`),
                CONSTRAINT `uq_stars_26_2` UNIQUE (`class_id`, `ticket_id`),
                CONSTRAINT `uq_stars_26_3` UNIQUE (`class_id`, `action_id`),
                CONSTRAINT `uq_stars_26_4` UNIQUE (`class_id`, `transaction_id`),
                CONSTRAINT `uq_stars_26_5` UNIQUE (`class_id`, `claim_action_id`),
                CONSTRAINT `uq_stars_26_6` UNIQUE (`class_id`, `student_id`, `item_id`),
                CONSTRAINT `uq_stars_26_7` UNIQUE (`class_id`, `id`, `student_id`, `item_id`),
                CONSTRAINT `fk_stars_26_1` FOREIGN KEY (`class_id`) REFERENCES `stars_classes` (`class_id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT `fk_stars_26_2` FOREIGN KEY (`class_id`, `event_id`, `ticket_id`, `student_id`) REFERENCES `stars_tickets` (`class_id`, `event_id`, `id`, `student_id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT `fk_stars_26_3` FOREIGN KEY (`class_id`, `event_id`, `prize_id`) REFERENCES `stars_wheel_prizes` (`class_id`, `event_id`, `id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT `fk_stars_26_4` FOREIGN KEY (`class_id`, `event_id`, `prize_id`, `item_id`) REFERENCES `stars_chest_items` (`class_id`, `event_id`, `prize_id`, `item_id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT `fk_stars_26_5` FOREIGN KEY (`class_id`, `transaction_id`, `student_id`) REFERENCES `stars_transactions` (`class_id`, `id`, `student_id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT `fk_stars_26_6` FOREIGN KEY (`class_id`, `action_id`) REFERENCES `stars_actions` (`class_id`, `id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT `fk_stars_26_7` FOREIGN KEY (`class_id`, `claim_action_id`) REFERENCES `stars_actions` (`class_id`, `id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT `ck_stars_26_1` CHECK (item_id IS NULL OR transaction_id IS NULL),
                CONSTRAINT `ck_stars_26_2` CHECK (claimed_at IS NULL OR shown_at IS NOT NULL)
            ){$options}
            SQL);
        DB::statement('CREATE INDEX `ix_stars_26_1` ON `stars_spins` (`class_id`, `event_id`, `decided_at`)');
        DB::statement('CREATE INDEX `ix_stars_26_2` ON `stars_spins` (`class_id`, `event_id`, `claimed_at`)');
        DB::statement('CREATE INDEX `ix_stars_26_3` ON `stars_spins` (`class_id`, `student_id`, `decided_at`)');
        DB::statement('CREATE INDEX `ix_stars_26_4` ON `stars_spins` (`class_id`, `event_id`, `ticket_id`, `student_id`)');
        DB::statement('CREATE INDEX `ix_stars_26_5` ON `stars_spins` (`class_id`, `event_id`, `prize_id`)');
        DB::statement('CREATE INDEX `ix_stars_26_6` ON `stars_spins` (`class_id`, `event_id`, `prize_id`, `item_id`)');
        DB::statement('CREATE INDEX `ix_stars_26_7` ON `stars_spins` (`class_id`, `transaction_id`, `student_id`)');

        DB::statement(<<<SQL
            CREATE TABLE `stars_inventory` (
                `id` {$id},
                `class_id` BIGINT UNSIGNED NOT NULL,
                `student_id` BIGINT UNSIGNED NOT NULL,
                `item_id` BIGINT UNSIGNED NOT NULL,
                `source` VARCHAR(16) NOT NULL,
                `line_id` BIGINT UNSIGNED NULL,
                `spin_id` BIGINT UNSIGNED NULL,
                `action_id` BIGINT UNSIGNED NOT NULL,
                `acquired_at` DATETIME(6) NOT NULL,
                `revoked_at` DATETIME(6) NULL,
                `created_at` DATETIME(6) NOT NULL,
                `updated_at` DATETIME(6) NOT NULL,
                CONSTRAINT `uq_stars_27_1` UNIQUE (`class_id`, `id`),
                CONSTRAINT `uq_stars_27_2` UNIQUE (`class_id`, `student_id`, `item_id`),
                CONSTRAINT `uq_stars_27_3` UNIQUE (`class_id`, `line_id`),
                CONSTRAINT `uq_stars_27_4` UNIQUE (`class_id`, `spin_id`),
                CONSTRAINT `fk_stars_27_1` FOREIGN KEY (`class_id`) REFERENCES `stars_classes` (`class_id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT `fk_stars_27_2` FOREIGN KEY (`class_id`, `student_id`) REFERENCES `stars_memberships` (`class_id`, `student_id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT `fk_stars_27_3` FOREIGN KEY (`class_id`, `item_id`) REFERENCES `stars_items` (`class_id`, `id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT `fk_stars_27_4` FOREIGN KEY (`class_id`, `action_id`) REFERENCES `stars_actions` (`class_id`, `id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT `fk_stars_27_5` FOREIGN KEY (`class_id`, `line_id`, `student_id`, `item_id`) REFERENCES `stars_order_lines` (`class_id`, `id`, `student_id`, `item_id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT `fk_stars_27_6` FOREIGN KEY (`class_id`, `spin_id`, `student_id`, `item_id`) REFERENCES `stars_spins` (`class_id`, `id`, `student_id`, `item_id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT `ck_stars_27_1` CHECK ((source = 'shop' AND line_id IS NOT NULL AND spin_id IS NULL) OR (source = 'wheel' AND line_id IS NULL AND spin_id IS NOT NULL) OR (source IN ('starter','achievement') AND line_id IS NULL AND spin_id IS NULL)),
                CONSTRAINT `ck_stars_27_2` CHECK (revoked_at IS NULL OR source = 'shop')
            ){$options}
            SQL);
        DB::statement('CREATE INDEX `ix_stars_27_1` ON `stars_inventory` (`class_id`, `student_id`, `revoked_at`)');
        DB::statement('CREATE INDEX `ix_stars_27_2` ON `stars_inventory` (`class_id`, `item_id`)');
        DB::statement('CREATE INDEX `ix_stars_27_3` ON `stars_inventory` (`class_id`, `action_id`)');
        DB::statement('CREATE INDEX `ix_stars_27_4` ON `stars_inventory` (`class_id`, `line_id`, `student_id`, `item_id`)');
        DB::statement('CREATE INDEX `ix_stars_27_5` ON `stars_inventory` (`class_id`, `spin_id`, `student_id`, `item_id`)');

        // A dedicated Product per event keeps ordinary CherryCamp stock independent.
        Schema::table('products', function ($table) {
            $table->unsignedBigInteger('stars_event_id')->nullable()->index();
        });
    }

    public function down(): void
    {
        if (DB::table('products')->whereNotNull('stars_event_id')->exists() || DB::table('stars_tickets')->exists()) {
            throw new RuntimeException('Cannot remove an active Stars wheel.');
        }
        Schema::table('products', function ($table) {
            $table->dropIndex(['stars_event_id']);
            $table->dropColumn('stars_event_id');
        });
        Schema::dropIfExists('stars_inventory');
        Schema::dropIfExists('stars_spins');
        Schema::dropIfExists('stars_tickets');
        Schema::dropIfExists('stars_chest_items');
        Schema::dropIfExists('stars_wheel_prizes');
        Schema::dropIfExists('stars_order_lines');
        Schema::dropIfExists('stars_discounts');
        Schema::dropIfExists('stars_items');
        Schema::dropIfExists('stars_collections');
    }
};
