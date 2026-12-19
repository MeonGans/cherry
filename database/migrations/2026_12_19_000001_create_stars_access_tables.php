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
            CREATE TABLE `stars_classes` (
                `class_id` {$id},
                `code` VARCHAR(40) NOT NULL,
                `name` VARCHAR(100) NOT NULL,
                `teacher_user_id` BIGINT UNSIGNED NOT NULL,
                `timezone` VARCHAR(48) NOT NULL DEFAULT 'Europe/Kyiv',
                `bot_key` VARCHAR(48) NOT NULL,
                `is_active` TINYINT UNSIGNED NOT NULL DEFAULT 1,
                `roster_version` INT UNSIGNED NOT NULL DEFAULT 1,
                `created_at` DATETIME(6) NOT NULL,
                `updated_at` DATETIME(6) NOT NULL,
                CONSTRAINT `uq_stars_01_1` UNIQUE (`code`),
                CONSTRAINT `uq_stars_01_2` UNIQUE (`bot_key`),
                CONSTRAINT `ck_stars_01_1` CHECK (is_active IN (0, 1)),
                CONSTRAINT uq_stars_teacher UNIQUE (class_id, teacher_user_id)
            ){$options}
            SQL);
        DB::statement('CREATE INDEX `ix_stars_01_1` ON `stars_classes` (`teacher_user_id`, `is_active`)');

        DB::statement(<<<SQL
            CREATE TABLE `stars_students` (
                `id` {$id},
                `class_id` BIGINT UNSIGNED NOT NULL,
                `full_name` VARCHAR(190) NOT NULL,
                `display_name` VARCHAR(80) NOT NULL,
                `public_alias` VARCHAR(80) NOT NULL,
                `telegram_id` BIGINT UNSIGNED NULL,
                `activated_at` DATETIME(6) NULL,
                `is_active` TINYINT UNSIGNED NOT NULL DEFAULT 1,
                `balance` BIGINT NOT NULL DEFAULT 0,
                `total_earned_stars` BIGINT UNSIGNED NOT NULL DEFAULT 0,
                `notify_awards` TINYINT UNSIGNED NOT NULL DEFAULT 1,
                `notify_tickets` TINYINT UNSIGNED NOT NULL DEFAULT 1,
                `auth_version` INT UNSIGNED NOT NULL DEFAULT 1,
                `created_at` DATETIME(6) NOT NULL,
                `updated_at` DATETIME(6) NOT NULL,
                CONSTRAINT `uq_stars_02_1` UNIQUE (`class_id`, `id`),
                CONSTRAINT `uq_stars_02_2` UNIQUE (`telegram_id`),
                CONSTRAINT `fk_stars_02_1` FOREIGN KEY (`class_id`) REFERENCES `stars_classes` (`class_id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT `ck_stars_02_1` CHECK (is_active IN (0, 1)),
                CONSTRAINT `ck_stars_02_2` CHECK (notify_awards IN (0, 1)),
                CONSTRAINT `ck_stars_02_3` CHECK (notify_tickets IN (0, 1))
            ){$options}
            SQL);
        DB::statement('CREATE INDEX `ix_stars_02_1` ON `stars_students` (`class_id`, `is_active`, `id`)');

        DB::statement(<<<SQL
            CREATE TABLE `stars_memberships` (
                `id` {$id},
                `class_id` BIGINT UNSIGNED NOT NULL,
                `student_id` BIGINT UNSIGNED NOT NULL,
                `joined_at` DATETIME(6) NOT NULL,
                `left_at` DATETIME(6) NULL,
                `human_external_id` VARCHAR(100) NULL,
                `created_at` DATETIME(6) NOT NULL,
                `updated_at` DATETIME(6) NOT NULL,
                CONSTRAINT `uq_stars_03_1` UNIQUE (`class_id`, `id`),
                CONSTRAINT `uq_stars_03_2` UNIQUE (`class_id`, `student_id`),
                CONSTRAINT `uq_stars_03_3` UNIQUE (`class_id`, `human_external_id`),
                CONSTRAINT `fk_stars_03_1` FOREIGN KEY (`class_id`) REFERENCES `stars_classes` (`class_id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT `fk_stars_03_2` FOREIGN KEY (`student_id`) REFERENCES `stars_students` (`id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT `ck_stars_03_1` CHECK (left_at IS NULL OR left_at >= joined_at)
            ){$options}
            SQL);
        DB::statement('CREATE INDEX `ix_stars_03_1` ON `stars_memberships` (`class_id`, `left_at`, `student_id`)');
        DB::statement('CREATE INDEX `ix_stars_03_2` ON `stars_memberships` (`student_id`)');

        DB::statement(<<<SQL
            CREATE TABLE `stars_activation_codes` (
                `id` {$id},
                `class_id` BIGINT UNSIGNED NOT NULL,
                `student_id` BIGINT UNSIGNED NOT NULL,
                `code_digest` BINARY(32) NOT NULL,
                `used_at` DATETIME(6) NULL,
                `revoked_at` DATETIME(6) NULL,
                `expires_at` DATETIME(6) NULL,
                `created_at` DATETIME(6) NOT NULL,
                `updated_at` DATETIME(6) NOT NULL,
                CONSTRAINT `uq_stars_04_1` UNIQUE (`class_id`, `id`),
                CONSTRAINT `uq_stars_04_2` UNIQUE (`code_digest`),
                CONSTRAINT `fk_stars_04_1` FOREIGN KEY (`class_id`) REFERENCES `stars_classes` (`class_id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT `fk_stars_04_2` FOREIGN KEY (`class_id`, `student_id`) REFERENCES `stars_memberships` (`class_id`, `student_id`) ON DELETE RESTRICT ON UPDATE RESTRICT
            ){$options}
            SQL);
        DB::statement('CREATE INDEX `ix_stars_04_1` ON `stars_activation_codes` (`class_id`, `student_id`, `used_at`, `revoked_at`)');

        DB::statement(<<<SQL
            CREATE TABLE `stars_sync_tokens` (
                `id` {$id},
                `class_id` BIGINT UNSIGNED NOT NULL,
                `teacher_user_id` BIGINT UNSIGNED NOT NULL,
                `sanctum_token_id` BIGINT UNSIGNED NULL,
                `revoked_at` DATETIME(6) NULL,
                `created_at` DATETIME(6) NOT NULL,
                `updated_at` DATETIME(6) NOT NULL,
                CONSTRAINT `uq_stars_05_1` UNIQUE (`class_id`, `id`),
                CONSTRAINT `uq_stars_05_2` UNIQUE (`sanctum_token_id`),
                CONSTRAINT `fk_stars_05_1` FOREIGN KEY (`class_id`) REFERENCES `stars_classes` (`class_id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT fk_stars_teacher FOREIGN KEY (class_id, teacher_user_id) REFERENCES stars_classes (class_id, teacher_user_id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT fk_stars_pat FOREIGN KEY (sanctum_token_id) REFERENCES personal_access_tokens (id) ON DELETE SET NULL ON UPDATE RESTRICT
            ){$options}
            SQL);
        DB::statement('CREATE INDEX `ix_stars_05_1` ON `stars_sync_tokens` (`class_id`, `teacher_user_id`, `revoked_at`)');

        DB::statement(<<<SQL
            CREATE TABLE `stars_mini_sessions` (
                `id` {$id},
                `class_id` BIGINT UNSIGNED NOT NULL,
                `student_id` BIGINT UNSIGNED NOT NULL,
                `init_hash` BINARY(32) NOT NULL,
                `token_hash` BINARY(32) NOT NULL,
                `auth_version` INT UNSIGNED NOT NULL,
                `expires_at` DATETIME(6) NOT NULL,
                `revoked_at` DATETIME(6) NULL,
                `created_at` DATETIME(6) NOT NULL,
                `updated_at` DATETIME(6) NOT NULL,
                CONSTRAINT `uq_stars_06_1` UNIQUE (`class_id`, `id`),
                CONSTRAINT `uq_stars_06_2` UNIQUE (`token_hash`),
                CONSTRAINT `uq_stars_06_3` UNIQUE (`class_id`, `init_hash`),
                CONSTRAINT `fk_stars_06_1` FOREIGN KEY (`class_id`) REFERENCES `stars_classes` (`class_id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT `fk_stars_06_2` FOREIGN KEY (`class_id`, `student_id`) REFERENCES `stars_memberships` (`class_id`, `student_id`) ON DELETE RESTRICT ON UPDATE RESTRICT
            ){$options}
            SQL);
        DB::statement('CREATE INDEX `ix_stars_06_1` ON `stars_mini_sessions` (`class_id`, `student_id`, `expires_at`)');
        DB::statement('CREATE INDEX `ix_stars_06_2` ON `stars_mini_sessions` (`expires_at`)');

        DB::statement(<<<SQL
            CREATE TABLE `stars_bot_updates` (
                `id` {$id},
                `class_id` BIGINT UNSIGNED NOT NULL,
                `update_id` BIGINT UNSIGNED NOT NULL,
                `processed_at` DATETIME(6) NOT NULL,
                `created_at` DATETIME(6) NOT NULL,
                CONSTRAINT `uq_stars_07_1` UNIQUE (`class_id`, `id`),
                CONSTRAINT `uq_stars_07_2` UNIQUE (`class_id`, `update_id`),
                CONSTRAINT `fk_stars_07_1` FOREIGN KEY (`class_id`) REFERENCES `stars_classes` (`class_id`) ON DELETE RESTRICT ON UPDATE RESTRICT
            ){$options}
            SQL);

        DB::statement(<<<SQL
            CREATE TABLE `stars_actions` (
                `id` {$id},
                `class_id` BIGINT UNSIGNED NOT NULL,
                `actor_kind` VARCHAR(16) NOT NULL,
                `actor_key` VARCHAR(64) NOT NULL,
                `operation` VARCHAR(48) NOT NULL,
                `request_key` BINARY(32) NOT NULL,
                `payload_hash` BINARY(32) NOT NULL,
                `result_json` JSON NULL,
                `performed_at` DATETIME(6) NOT NULL,
                `created_at` DATETIME(6) NOT NULL,
                CONSTRAINT `uq_stars_08_1` UNIQUE (`class_id`, `id`),
                CONSTRAINT `uq_stars_08_2` UNIQUE (`class_id`, `actor_kind`, `actor_key`, `operation`, `request_key`),
                CONSTRAINT `fk_stars_08_1` FOREIGN KEY (`class_id`) REFERENCES `stars_classes` (`class_id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT `ck_stars_08_1` CHECK (actor_kind IN ('admin', 'student', 'bot', 'extension', 'system'))
            ){$options}
            SQL);
        DB::statement('CREATE INDEX `ix_stars_08_1` ON `stars_actions` (`class_id`, `operation`, `performed_at`)');
        DB::statement('CREATE INDEX `ix_stars_08_2` ON `stars_actions` (`class_id`, `performed_at`, `id`)');
    }

    public function down(): void
    {
        Schema::dropIfExists('stars_actions');
        Schema::dropIfExists('stars_bot_updates');
        Schema::dropIfExists('stars_mini_sessions');
        Schema::dropIfExists('stars_sync_tokens');
        Schema::dropIfExists('stars_activation_codes');
        Schema::dropIfExists('stars_memberships');
        Schema::dropIfExists('stars_students');
        Schema::dropIfExists('stars_classes');
    }
};
