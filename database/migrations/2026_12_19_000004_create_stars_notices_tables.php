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
            CREATE TABLE `stars_outbox` (
                `id` {$id},
                `class_id` BIGINT UNSIGNED NOT NULL,
                `student_id` BIGINT UNSIGNED NOT NULL,
                `delivery_key` BINARY(32) NOT NULL,
                `kind` VARCHAR(24) NOT NULL,
                `status` VARCHAR(16) NOT NULL,
                `due_at` DATETIME(6) NOT NULL,
                `expires_at` DATETIME(6) NULL,
                `lease_until` DATETIME(6) NULL,
                `attempts` SMALLINT UNSIGNED NOT NULL DEFAULT 0,
                `telegram_message_id` BIGINT UNSIGNED NULL,
                `sent_at` DATETIME(6) NULL,
                `error_code` VARCHAR(48) NULL,
                `created_at` DATETIME(6) NOT NULL,
                `updated_at` DATETIME(6) NOT NULL,
                CONSTRAINT `uq_stars_35_1` UNIQUE (`class_id`, `id`),
                CONSTRAINT `uq_stars_35_2` UNIQUE (`class_id`, `student_id`, `delivery_key`),
                CONSTRAINT `uq_stars_35_3` UNIQUE (`class_id`, `id`, `student_id`),
                CONSTRAINT `fk_stars_35_1` FOREIGN KEY (`class_id`) REFERENCES `stars_classes` (`class_id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT `fk_stars_35_2` FOREIGN KEY (`class_id`, `student_id`) REFERENCES `stars_memberships` (`class_id`, `student_id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT `ck_stars_35_1` CHECK (status IN ('ready', 'sending', 'sent', 'cancelled', 'failed', 'unknown'))
            ){$options}
            SQL);
        DB::statement('CREATE INDEX `ix_stars_35_1` ON `stars_outbox` (`status`, `due_at`, `id`)');
        DB::statement('CREATE INDEX `ix_stars_35_2` ON `stars_outbox` (`status`, `lease_until`)');

        DB::statement(<<<SQL
            CREATE TABLE `stars_notices` (
                `id` {$id},
                `class_id` BIGINT UNSIGNED NOT NULL,
                `student_id` BIGINT UNSIGNED NOT NULL,
                `action_id` BIGINT UNSIGNED NOT NULL,
                `notice_key` BINARY(32) NOT NULL,
                `kind` VARCHAR(32) NOT NULL,
                `data_json` JSON NOT NULL,
                `visible_at` DATETIME(6) NULL,
                `seen_at` DATETIME(6) NULL,
                `digest_day` DATE NULL,
                `suppressed_at` DATETIME(6) NULL,
                `outbox_id` BIGINT UNSIGNED NULL,
                `created_at` DATETIME(6) NOT NULL,
                `updated_at` DATETIME(6) NOT NULL,
                CONSTRAINT `uq_stars_36_1` UNIQUE (`class_id`, `id`),
                CONSTRAINT `uq_stars_36_2` UNIQUE (`class_id`, `student_id`, `notice_key`),
                CONSTRAINT `fk_stars_36_1` FOREIGN KEY (`class_id`) REFERENCES `stars_classes` (`class_id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT `fk_stars_36_2` FOREIGN KEY (`class_id`, `student_id`) REFERENCES `stars_memberships` (`class_id`, `student_id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT `fk_stars_36_3` FOREIGN KEY (`class_id`, `action_id`) REFERENCES `stars_actions` (`class_id`, `id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT `fk_stars_36_4` FOREIGN KEY (`class_id`, `outbox_id`, `student_id`) REFERENCES `stars_outbox` (`class_id`, `id`, `student_id`) ON DELETE RESTRICT ON UPDATE RESTRICT
            ){$options}
            SQL);
        DB::statement('CREATE INDEX `ix_stars_36_1` ON `stars_notices` (`class_id`, `student_id`, `visible_at`, `seen_at`)');
        DB::statement('CREATE INDEX `ix_stars_36_2` ON `stars_notices` (`class_id`, `digest_day`, `student_id`, `outbox_id`)');
        DB::statement('CREATE INDEX `ix_stars_36_3` ON `stars_notices` (`class_id`, `action_id`)');
        DB::statement('CREATE INDEX `ix_stars_36_4` ON `stars_notices` (`class_id`, `outbox_id`, `student_id`)');
    }

    public function down(): void
    {
        Schema::dropIfExists('stars_notices');
        Schema::dropIfExists('stars_outbox');
    }
};
