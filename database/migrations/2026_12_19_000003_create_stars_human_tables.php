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
            CREATE TABLE `stars_human_terms` (
                `id` {$id},
                `class_id` BIGINT UNSIGNED NOT NULL,
                `year_start` SMALLINT UNSIGNED NOT NULL,
                `term_no` TINYINT UNSIGNED NOT NULL,
                `config_version` INT UNSIGNED NOT NULL DEFAULT 1,
                `sync_version` BIGINT UNSIGNED NOT NULL DEFAULT 0,
                `published_at` DATETIME(6) NULL,
                `published_action_id` BIGINT UNSIGNED NULL,
                `created_at` DATETIME(6) NOT NULL,
                `updated_at` DATETIME(6) NOT NULL,
                CONSTRAINT `uq_stars_13_1` UNIQUE (`class_id`, `id`),
                CONSTRAINT `uq_stars_13_2` UNIQUE (`class_id`, `year_start`, `term_no`),
                CONSTRAINT `fk_stars_13_1` FOREIGN KEY (`class_id`) REFERENCES `stars_classes` (`class_id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT `fk_stars_13_2` FOREIGN KEY (`class_id`, `published_action_id`) REFERENCES `stars_actions` (`class_id`, `id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT `ck_stars_13_1` CHECK (term_no IN (1, 2))
            ){$options}
            SQL);
        DB::statement('CREATE INDEX `ix_stars_13_1` ON `stars_human_terms` (`class_id`, `published_action_id`)');

        DB::statement(<<<SQL
            CREATE TABLE `stars_human_courses` (
                `id` {$id},
                `class_id` BIGINT UNSIGNED NOT NULL,
                `term_id` BIGINT UNSIGNED NOT NULL,
                `course_code` VARCHAR(96) NOT NULL,
                `subject_key` VARCHAR(64) NOT NULL,
                `title` VARCHAR(160) NOT NULL,
                `is_enabled` TINYINT UNSIGNED NOT NULL DEFAULT 1,
                `created_at` DATETIME(6) NOT NULL,
                `updated_at` DATETIME(6) NOT NULL,
                CONSTRAINT `uq_stars_14_1` UNIQUE (`class_id`, `id`),
                CONSTRAINT `uq_stars_14_2` UNIQUE (`class_id`, `term_id`, `course_code`),
                CONSTRAINT `uq_stars_14_3` UNIQUE (`class_id`, `id`, `term_id`),
                CONSTRAINT `fk_stars_14_1` FOREIGN KEY (`class_id`) REFERENCES `stars_classes` (`class_id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT `fk_stars_14_2` FOREIGN KEY (`class_id`, `term_id`) REFERENCES `stars_human_terms` (`class_id`, `id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT `ck_stars_14_1` CHECK (is_enabled IN (0, 1))
            ){$options}
            SQL);
        DB::statement('CREATE INDEX `ix_stars_14_1` ON `stars_human_courses` (`class_id`, `term_id`, `is_enabled`)');
        DB::statement('CREATE INDEX `ix_stars_14_2` ON `stars_human_courses` (`class_id`, `subject_key`, `term_id`)');

        DB::statement(<<<SQL
            CREATE TABLE `stars_human_roster` (
                `id` {$id},
                `class_id` BIGINT UNSIGNED NOT NULL,
                `term_id` BIGINT UNSIGNED NOT NULL,
                `student_id` BIGINT UNSIGNED NOT NULL,
                `course_id` BIGINT UNSIGNED NOT NULL,
                `subgroup` VARCHAR(64) NOT NULL DEFAULT '',
                `is_expected` TINYINT UNSIGNED NOT NULL DEFAULT 1,
                `created_at` DATETIME(6) NOT NULL,
                `updated_at` DATETIME(6) NOT NULL,
                CONSTRAINT `uq_stars_15_1` UNIQUE (`class_id`, `id`),
                CONSTRAINT `uq_stars_15_2` UNIQUE (`class_id`, `term_id`, `student_id`, `course_id`, `subgroup`),
                CONSTRAINT `fk_stars_15_1` FOREIGN KEY (`class_id`) REFERENCES `stars_classes` (`class_id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT `fk_stars_15_2` FOREIGN KEY (`class_id`, `student_id`) REFERENCES `stars_memberships` (`class_id`, `student_id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT `fk_stars_15_3` FOREIGN KEY (`class_id`, `course_id`, `term_id`) REFERENCES `stars_human_courses` (`class_id`, `id`, `term_id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT `ck_stars_15_1` CHECK (is_expected IN (0, 1))
            ){$options}
            SQL);
        DB::statement('CREATE INDEX `ix_stars_15_1` ON `stars_human_roster` (`class_id`, `course_id`, `term_id`)');
        DB::statement('CREATE INDEX `ix_stars_15_2` ON `stars_human_roster` (`class_id`, `student_id`)');

        DB::statement(<<<SQL
            CREATE TABLE `stars_human_runs` (
                `id` {$id},
                `class_id` BIGINT UNSIGNED NOT NULL,
                `term_id` BIGINT UNSIGNED NOT NULL,
                `run_uuid` CHAR(36) NOT NULL,
                `payload_hash` BINARY(32) NOT NULL,
                `roster_version` INT UNSIGNED NOT NULL,
                `config_version` INT UNSIGNED NOT NULL,
                `base_version` BIGINT UNSIGNED NOT NULL,
                `status` VARCHAR(16) NOT NULL,
                `summary_json` JSON NULL,
                `received_at` DATETIME(6) NOT NULL,
                `action_id` BIGINT UNSIGNED NOT NULL,
                `created_at` DATETIME(6) NOT NULL,
                `updated_at` DATETIME(6) NOT NULL,
                CONSTRAINT `uq_stars_16_1` UNIQUE (`class_id`, `id`),
                CONSTRAINT `uq_stars_16_2` UNIQUE (`class_id`, `run_uuid`),
                CONSTRAINT `uq_stars_16_3` UNIQUE (`class_id`, `id`, `term_id`),
                CONSTRAINT `uq_stars_16_4` UNIQUE (`class_id`, `action_id`),
                CONSTRAINT `fk_stars_16_1` FOREIGN KEY (`class_id`) REFERENCES `stars_classes` (`class_id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT `fk_stars_16_2` FOREIGN KEY (`class_id`, `term_id`) REFERENCES `stars_human_terms` (`class_id`, `id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT `fk_stars_16_3` FOREIGN KEY (`class_id`, `action_id`) REFERENCES `stars_actions` (`class_id`, `id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT `ck_stars_16_1` CHECK (status IN ('rejected', 'review', 'preview', 'applied', 'superseded'))
            ){$options}
            SQL);
        DB::statement('CREATE INDEX `ix_stars_16_1` ON `stars_human_runs` (`class_id`, `term_id`, `status`, `received_at`)');

        DB::statement(<<<SQL
            CREATE TABLE `stars_human_revisions` (
                `id` {$id},
                `class_id` BIGINT UNSIGNED NOT NULL,
                `run_id` BIGINT UNSIGNED NOT NULL,
                `term_id` BIGINT UNSIGNED NOT NULL,
                `student_id` BIGINT UNSIGNED NOT NULL,
                `previous_id` BIGINT UNSIGNED NULL,
                `content_hash` BINARY(32) NOT NULL,
                `status` VARCHAR(16) NOT NULL,
                `base_points` INT UNSIGNED NOT NULL,
                `progress_points` INT UNSIGNED NOT NULL,
                `streak_points` TINYINT UNSIGNED NOT NULL,
                `diff` BIGINT NOT NULL,
                `breakdown_json` JSON NOT NULL,
                `transaction_id` BIGINT UNSIGNED NULL,
                `decision_action_id` BIGINT UNSIGNED NULL,
                `confirmed_at` DATETIME(6) NULL,
                `created_at` DATETIME(6) NOT NULL,
                `updated_at` DATETIME(6) NOT NULL,
                CONSTRAINT `uq_stars_17_1` UNIQUE (`class_id`, `id`),
                CONSTRAINT `uq_stars_17_2` UNIQUE (`class_id`, `run_id`, `student_id`),
                CONSTRAINT `uq_stars_17_3` UNIQUE (`class_id`, `id`, `term_id`),
                CONSTRAINT `uq_stars_17_4` UNIQUE (`class_id`, `id`, `term_id`, `student_id`),
                CONSTRAINT `uq_stars_17_5` UNIQUE (`class_id`, `transaction_id`),
                CONSTRAINT `fk_stars_17_1` FOREIGN KEY (`class_id`) REFERENCES `stars_classes` (`class_id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT `fk_stars_17_2` FOREIGN KEY (`class_id`, `student_id`) REFERENCES `stars_memberships` (`class_id`, `student_id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT `fk_stars_17_3` FOREIGN KEY (`class_id`, `run_id`, `term_id`) REFERENCES `stars_human_runs` (`class_id`, `id`, `term_id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT `fk_stars_17_4` FOREIGN KEY (`class_id`, `previous_id`, `term_id`, `student_id`) REFERENCES `stars_human_revisions` (`class_id`, `id`, `term_id`, `student_id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT `fk_stars_17_5` FOREIGN KEY (`class_id`, `transaction_id`, `student_id`) REFERENCES `stars_transactions` (`class_id`, `id`, `student_id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT `fk_stars_17_6` FOREIGN KEY (`class_id`, `decision_action_id`) REFERENCES `stars_actions` (`class_id`, `id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT `ck_stars_17_1` CHECK (status IN ('preview', 'pending', 'deferred', 'confirmed', 'superseded')),
                CONSTRAINT `ck_stars_17_2` CHECK (streak_points IN (0, 5))
            ){$options}
            SQL);
        DB::statement('CREATE INDEX `ix_stars_17_1` ON `stars_human_revisions` (`class_id`, `student_id`, `term_id`, `status`, `id`)');
        DB::statement('CREATE INDEX `ix_stars_17_2` ON `stars_human_revisions` (`class_id`, `run_id`, `term_id`)');
        DB::statement('CREATE INDEX `ix_stars_17_3` ON `stars_human_revisions` (`class_id`, `previous_id`, `term_id`, `student_id`)');
        DB::statement('CREATE INDEX `ix_stars_17_4` ON `stars_human_revisions` (`class_id`, `transaction_id`, `student_id`)');
        DB::statement('CREATE INDEX `ix_stars_17_5` ON `stars_human_revisions` (`class_id`, `decision_action_id`)');

        DB::statement(<<<SQL
            CREATE TABLE `stars_human_grades` (
                `id` {$id},
                `class_id` BIGINT UNSIGNED NOT NULL,
                `revision_id` BIGINT UNSIGNED NOT NULL,
                `term_id` BIGINT UNSIGNED NOT NULL,
                `course_id` BIGINT UNSIGNED NOT NULL,
                `subgroup` VARCHAR(64) NOT NULL DEFAULT '',
                `ordinal` INT UNSIGNED NOT NULL,
                `mark_kind` VARCHAR(8) NOT NULL,
                `mark` TINYINT UNSIGNED NULL,
                `created_at` DATETIME(6) NOT NULL,
                CONSTRAINT `uq_stars_18_1` UNIQUE (`class_id`, `id`),
                CONSTRAINT `uq_stars_18_2` UNIQUE (`class_id`, `revision_id`, `course_id`, `subgroup`, `ordinal`),
                CONSTRAINT `fk_stars_18_1` FOREIGN KEY (`class_id`) REFERENCES `stars_classes` (`class_id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT `fk_stars_18_2` FOREIGN KEY (`class_id`, `revision_id`, `term_id`) REFERENCES `stars_human_revisions` (`class_id`, `id`, `term_id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT `fk_stars_18_3` FOREIGN KEY (`class_id`, `course_id`, `term_id`) REFERENCES `stars_human_courses` (`class_id`, `id`, `term_id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT `ck_stars_18_1` CHECK (ordinal >= 1),
                CONSTRAINT `ck_stars_18_2` CHECK ((mark_kind = 'number' AND mark IS NOT NULL AND mark BETWEEN 1 AND 12) OR (mark_kind IN ('na','empty') AND mark IS NULL))
            ){$options}
            SQL);
        DB::statement('CREATE INDEX `ix_stars_18_1` ON `stars_human_grades` (`class_id`, `course_id`, `term_id`)');
        DB::statement('CREATE INDEX `ix_stars_18_2` ON `stars_human_grades` (`class_id`, `revision_id`, `term_id`)');
    }

    public function down(): void
    {
        Schema::dropIfExists('stars_human_grades');
        Schema::dropIfExists('stars_human_revisions');
        Schema::dropIfExists('stars_human_runs');
        Schema::dropIfExists('stars_human_roster');
        Schema::dropIfExists('stars_human_courses');
        Schema::dropIfExists('stars_human_terms');
    }
};
