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
            CREATE TABLE `stars_semesters` (
                `id` {$id},
                `class_id` BIGINT UNSIGNED NOT NULL,
                `name` VARCHAR(100) NOT NULL,
                `starts_at` DATETIME(6) NOT NULL,
                `created_at` DATETIME(6) NOT NULL,
                `updated_at` DATETIME(6) NOT NULL,
                CONSTRAINT `uq_stars_09_1` UNIQUE (`class_id`, `id`),
                CONSTRAINT `uq_stars_09_2` UNIQUE (`class_id`, `starts_at`),
                CONSTRAINT `fk_stars_09_1` FOREIGN KEY (`class_id`) REFERENCES `stars_classes` (`class_id`) ON DELETE RESTRICT ON UPDATE RESTRICT
            ){$options}
            SQL);

        DB::statement(<<<SQL
            CREATE TABLE `stars_wheel_events` (
                `id` {$id},
                `class_id` BIGINT UNSIGNED NOT NULL,
                `semester_id` BIGINT UNSIGNED NOT NULL,
                `name` VARCHAR(120) NOT NULL,
                `native_wheel_key` VARCHAR(100) NULL,
                `wheel_starts_at` DATETIME(6) NULL,
                `status` VARCHAR(16) NOT NULL,
                `finished_at` DATETIME(6) NULL,
                `finish_action_id` BIGINT UNSIGNED NULL,
                `created_at` DATETIME(6) NOT NULL,
                `updated_at` DATETIME(6) NOT NULL,
                CONSTRAINT `uq_stars_10_1` UNIQUE (`class_id`, `id`),
                CONSTRAINT `uq_stars_10_2` UNIQUE (`class_id`, `semester_id`),
                CONSTRAINT `uq_stars_10_3` UNIQUE (`native_wheel_key`),
                CONSTRAINT `uq_stars_10_4` UNIQUE (`class_id`, `finish_action_id`),
                CONSTRAINT `fk_stars_10_1` FOREIGN KEY (`class_id`) REFERENCES `stars_classes` (`class_id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT `fk_stars_10_2` FOREIGN KEY (`class_id`, `semester_id`) REFERENCES `stars_semesters` (`class_id`, `id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT `fk_stars_10_3` FOREIGN KEY (`class_id`, `finish_action_id`) REFERENCES `stars_actions` (`class_id`, `id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT `ck_stars_10_1` CHECK (status IN ('draft', 'planned', 'live', 'finished'))
            ){$options}
            SQL);
        DB::statement('CREATE INDEX `ix_stars_10_1` ON `stars_wheel_events` (`class_id`, `status`, `wheel_starts_at`)');

        DB::statement(<<<SQL
            CREATE TABLE `stars_exchanges` (
                `id` {$id},
                `class_id` BIGINT UNSIGNED NOT NULL,
                `event_id` BIGINT UNSIGNED NOT NULL,
                `opens_at` DATETIME(6) NOT NULL,
                `closes_at` DATETIME(6) NOT NULL,
                `remind_at` DATETIME(6) NOT NULL,
                `ticket_price` INT UNSIGNED NOT NULL,
                `status` VARCHAR(16) NOT NULL,
                `next_semester_id` BIGINT UNSIGNED NULL,
                `closed_at` DATETIME(6) NULL,
                `version` INT UNSIGNED NOT NULL DEFAULT 1,
                `reminder_done_at` DATETIME(6) NULL,
                `created_at` DATETIME(6) NOT NULL,
                `updated_at` DATETIME(6) NOT NULL,
                CONSTRAINT `uq_stars_11_1` UNIQUE (`class_id`, `id`),
                CONSTRAINT `uq_stars_11_2` UNIQUE (`class_id`, `event_id`),
                CONSTRAINT `uq_stars_11_3` UNIQUE (`class_id`, `next_semester_id`),
                CONSTRAINT `fk_stars_11_1` FOREIGN KEY (`class_id`) REFERENCES `stars_classes` (`class_id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT `fk_stars_11_2` FOREIGN KEY (`class_id`, `event_id`) REFERENCES `stars_wheel_events` (`class_id`, `id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT `fk_stars_11_3` FOREIGN KEY (`class_id`, `next_semester_id`) REFERENCES `stars_semesters` (`class_id`, `id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT `ck_stars_11_1` CHECK (status IN ('draft', 'scheduled', 'closed')),
                CONSTRAINT `ck_stars_11_2` CHECK (opens_at < closes_at),
                CONSTRAINT `ck_stars_11_3` CHECK (remind_at < closes_at),
                CONSTRAINT `ck_stars_11_4` CHECK (ticket_price > 0),
                CONSTRAINT `ck_stars_11_5` CHECK ((status = 'closed' AND closed_at IS NOT NULL AND next_semester_id IS NOT NULL) OR (status <> 'closed' AND closed_at IS NULL AND next_semester_id IS NULL))
            ){$options}
            SQL);
        DB::statement('CREATE INDEX `ix_stars_11_1` ON `stars_exchanges` (`status`, `closes_at`)');
        DB::statement('CREATE INDEX `ix_stars_11_2` ON `stars_exchanges` (`status`, `remind_at`)');
        DB::statement('CREATE INDEX `ix_stars_11_3` ON `stars_exchanges` (`class_id`, `status`, `opens_at`)');

        DB::statement(<<<SQL
            CREATE TABLE `stars_transactions` (
                `id` {$id},
                `class_id` BIGINT UNSIGNED NOT NULL,
                `student_id` BIGINT UNSIGNED NOT NULL,
                `semester_id` BIGINT UNSIGNED NOT NULL,
                `limit_semester_id` BIGINT UNSIGNED NOT NULL,
                `action_id` BIGINT UNSIGNED NOT NULL,
                `kind` VARCHAR(32) NOT NULL,
                `business_key` BINARY(32) NOT NULL,
                `delta` BIGINT NOT NULL,
                `limit_delta` BIGINT NOT NULL,
                `earned_delta` BIGINT NOT NULL,
                `balance_after` BIGINT NOT NULL,
                `earned_after` BIGINT UNSIGNED NOT NULL,
                `origin_id` BIGINT UNSIGNED NULL,
                `note` VARCHAR(500) NULL,
                `detail_json` JSON NULL,
                `posted_at` DATETIME(6) NOT NULL,
                `created_at` DATETIME(6) NOT NULL,
                CONSTRAINT `uq_stars_12_1` UNIQUE (`class_id`, `id`),
                CONSTRAINT `uq_stars_12_2` UNIQUE (`class_id`, `business_key`),
                CONSTRAINT `uq_stars_12_3` UNIQUE (`class_id`, `id`, `student_id`),
                CONSTRAINT `fk_stars_12_1` FOREIGN KEY (`class_id`) REFERENCES `stars_classes` (`class_id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT `fk_stars_12_2` FOREIGN KEY (`class_id`, `student_id`) REFERENCES `stars_memberships` (`class_id`, `student_id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT `fk_stars_12_3` FOREIGN KEY (`class_id`, `semester_id`) REFERENCES `stars_semesters` (`class_id`, `id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT `fk_stars_12_4` FOREIGN KEY (`class_id`, `limit_semester_id`) REFERENCES `stars_semesters` (`class_id`, `id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT `fk_stars_12_5` FOREIGN KEY (`class_id`, `action_id`) REFERENCES `stars_actions` (`class_id`, `id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT `fk_stars_12_6` FOREIGN KEY (`class_id`, `origin_id`, `student_id`) REFERENCES `stars_transactions` (`class_id`, `id`, `student_id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT `ck_stars_12_1` CHECK (delta <> 0),
                CONSTRAINT `ck_stars_12_2` CHECK (kind IN ('human', 'human_adjust', 'manual', 'ticket', 'ticket_void', 'ticket_return', 'shop', 'shop_return', 'firefly', 'wheel_stars'))
            ){$options}
            SQL);
        DB::statement('CREATE INDEX `ix_stars_12_1` ON `stars_transactions` (`class_id`, `student_id`, `semester_id`, `posted_at`, `id`)');
        DB::statement('CREATE INDEX `ix_stars_12_2` ON `stars_transactions` (`class_id`, `student_id`, `limit_semester_id`)');
        DB::statement('CREATE INDEX `ix_stars_12_3` ON `stars_transactions` (`class_id`, `student_id`, `posted_at`, `id`)');
        DB::statement('CREATE INDEX `ix_stars_12_4` ON `stars_transactions` (`class_id`, `action_id`, `student_id`)');
        DB::statement('CREATE INDEX `ix_stars_12_5` ON `stars_transactions` (`class_id`, `semester_id`)');
        DB::statement('CREATE INDEX `ix_stars_12_6` ON `stars_transactions` (`class_id`, `limit_semester_id`)');
        DB::statement('CREATE INDEX `ix_stars_12_7` ON `stars_transactions` (`class_id`, `origin_id`, `student_id`)');
    }

    public function down(): void
    {
        Schema::dropIfExists('stars_transactions');
        Schema::dropIfExists('stars_exchanges');
        Schema::dropIfExists('stars_wheel_events');
        Schema::dropIfExists('stars_semesters');
    }
};
