<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $sqlite = DB::getDriverName() === 'sqlite';
        $id = $sqlite ? 'INTEGER PRIMARY KEY AUTOINCREMENT' : 'BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY';
        $options = $sqlite ? '' : ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';

        DB::statement(<<<SQL
            CREATE TABLE `stars_profile_changes` (
                `id` {$id},
                `class_id` BIGINT UNSIGNED NOT NULL,
                `student_id` BIGINT UNSIGNED NOT NULL,
                `action_id` BIGINT UNSIGNED NOT NULL,
                `reason` VARCHAR(16) NOT NULL,
                `avatar_id` BIGINT UNSIGNED NOT NULL,
                `frame_id` BIGINT UNSIGNED NOT NULL,
                `background_id` BIGINT UNSIGNED NOT NULL,
                `saved_at` DATETIME(6) NOT NULL,
                `created_at` DATETIME(6) NOT NULL,
                CONSTRAINT `uq_stars_28_1` UNIQUE (`class_id`, `id`),
                CONSTRAINT `uq_stars_28_2` UNIQUE (`class_id`, `student_id`, `action_id`),
                CONSTRAINT `fk_stars_28_1` FOREIGN KEY (`class_id`) REFERENCES `stars_classes` (`class_id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT `fk_stars_28_2` FOREIGN KEY (`class_id`, `student_id`) REFERENCES `stars_memberships` (`class_id`, `student_id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT `fk_stars_28_3` FOREIGN KEY (`class_id`, `action_id`) REFERENCES `stars_actions` (`class_id`, `id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT `fk_stars_28_4` FOREIGN KEY (`class_id`, `student_id`, `avatar_id`) REFERENCES `stars_inventory` (`class_id`, `student_id`, `item_id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT `fk_stars_28_5` FOREIGN KEY (`class_id`, `student_id`, `frame_id`) REFERENCES `stars_inventory` (`class_id`, `student_id`, `item_id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT `fk_stars_28_6` FOREIGN KEY (`class_id`, `student_id`, `background_id`) REFERENCES `stars_inventory` (`class_id`, `student_id`, `item_id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT `ck_stars_28_1` CHECK (reason IN ('initial', 'student', 'refund'))
            ){$options}
            SQL);
        DB::statement('CREATE INDEX `ix_stars_28_1` ON `stars_profile_changes` (`class_id`, `student_id`, `id`)');
        DB::statement('CREATE INDEX `ix_stars_28_2` ON `stars_profile_changes` (`class_id`, `action_id`)');
        DB::statement('CREATE INDEX `ix_stars_28_3` ON `stars_profile_changes` (`class_id`, `student_id`, `avatar_id`)');
        DB::statement('CREATE INDEX `ix_stars_28_4` ON `stars_profile_changes` (`class_id`, `student_id`, `frame_id`)');
        DB::statement('CREATE INDEX `ix_stars_28_5` ON `stars_profile_changes` (`class_id`, `student_id`, `background_id`)');

        DB::statement(<<<SQL
            CREATE TABLE `stars_game_weeks` (
                `id` {$id},
                `class_id` BIGINT UNSIGNED NOT NULL,
                `week_start` DATE NOT NULL,
                `multiplier` TINYINT UNSIGNED NOT NULL DEFAULT 1,
                `game_mode` VARCHAR(16) NOT NULL,
                `announce` TINYINT UNSIGNED NOT NULL DEFAULT 0,
                `activated_at` DATETIME(6) NULL,
                `action_id` BIGINT UNSIGNED NULL,
                `created_at` DATETIME(6) NOT NULL,
                `updated_at` DATETIME(6) NOT NULL,
                CONSTRAINT `uq_stars_29_1` UNIQUE (`class_id`, `id`),
                CONSTRAINT `uq_stars_29_2` UNIQUE (`class_id`, `week_start`),
                CONSTRAINT `fk_stars_29_1` FOREIGN KEY (`class_id`) REFERENCES `stars_classes` (`class_id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT `fk_stars_29_2` FOREIGN KEY (`class_id`, `action_id`) REFERENCES `stars_actions` (`class_id`, `id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT `ck_stars_29_1` CHECK (multiplier IN (1,2)),
                CONSTRAINT `ck_stars_29_2` CHECK (game_mode IN ('active', 'practice', 'paused')),
                CONSTRAINT `ck_stars_29_3` CHECK (announce IN (0, 1))
            ){$options}
            SQL);
        DB::statement('CREATE INDEX `ix_stars_29_1` ON `stars_game_weeks` (`activated_at`, `week_start`)');
        DB::statement('CREATE INDEX `ix_stars_29_2` ON `stars_game_weeks` (`class_id`, `action_id`)');

        DB::statement(<<<SQL
            CREATE TABLE `stars_firefly_games` (
                `id` {$id},
                `class_id` BIGINT UNSIGNED NOT NULL,
                `student_id` BIGINT UNSIGNED NOT NULL,
                `week_id` BIGINT UNSIGNED NOT NULL,
                `start_action_id` BIGINT UNSIGNED NOT NULL,
                `status` VARCHAR(16) NOT NULL,
                `level_no` INT UNSIGNED NOT NULL,
                `sequence_json` JSON NULL,
                `version` INT UNSIGNED NOT NULL DEFAULT 1,
                `best_length` INT UNSIGNED NOT NULL DEFAULT 0,
                `started_at` DATETIME(6) NOT NULL,
                `end_action_id` BIGINT UNSIGNED NULL,
                `ended_at` DATETIME(6) NULL,
                `prior_record` INT UNSIGNED NULL,
                `improved` TINYINT UNSIGNED NOT NULL DEFAULT 0,
                `created_at` DATETIME(6) NOT NULL,
                `updated_at` DATETIME(6) NOT NULL,
                CONSTRAINT `uq_stars_30_1` UNIQUE (`class_id`, `id`),
                CONSTRAINT `uq_stars_30_2` UNIQUE (`class_id`, `start_action_id`),
                CONSTRAINT `uq_stars_30_3` UNIQUE (`class_id`, `id`, `student_id`, `week_id`),
                CONSTRAINT `uq_stars_30_4` UNIQUE (`class_id`, `id`, `student_id`),
                CONSTRAINT `fk_stars_30_1` FOREIGN KEY (`class_id`) REFERENCES `stars_classes` (`class_id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT `fk_stars_30_2` FOREIGN KEY (`class_id`, `student_id`) REFERENCES `stars_memberships` (`class_id`, `student_id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT `fk_stars_30_3` FOREIGN KEY (`class_id`, `week_id`) REFERENCES `stars_game_weeks` (`class_id`, `id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT `fk_stars_30_4` FOREIGN KEY (`class_id`, `start_action_id`) REFERENCES `stars_actions` (`class_id`, `id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT `fk_stars_30_end` FOREIGN KEY (`class_id`, `end_action_id`) REFERENCES `stars_actions` (`class_id`, `id`),
                CONSTRAINT `ck_stars_30_1` CHECK (status IN ('playing', 'completed', 'abandoned', 'expired')),
                CONSTRAINT `ck_stars_30_2` CHECK (level_no > 0),
                CONSTRAINT `ck_stars_30_3` CHECK (improved IN (0, 1))
            ){$options}
            SQL);
        DB::statement('CREATE INDEX `ix_stars_30_1` ON `stars_firefly_games` (`class_id`, `student_id`, `status`, `id`)');
        DB::statement('CREATE INDEX `ix_stars_30_2` ON `stars_firefly_games` (`class_id`, `week_id`, `status`)');
        DB::statement('CREATE INDEX `ix_stars_30_3` ON `stars_firefly_games` (`class_id`, `student_id`, `ended_at`, `id`)');

        DB::statement(<<<SQL
            CREATE TABLE `stars_firefly_rewards` (
                `id` {$id},
                `class_id` BIGINT UNSIGNED NOT NULL,
                `student_id` BIGINT UNSIGNED NOT NULL,
                `week_id` BIGINT UNSIGNED NOT NULL,
                `game_id` BIGINT UNSIGNED NOT NULL,
                `transaction_id` BIGINT UNSIGNED NOT NULL,
                `points` TINYINT UNSIGNED NOT NULL,
                `earned_at` DATETIME(6) NOT NULL,
                `created_at` DATETIME(6) NOT NULL,
                CONSTRAINT `uq_stars_31_1` UNIQUE (`class_id`, `id`),
                CONSTRAINT `uq_stars_31_2` UNIQUE (`class_id`, `student_id`, `week_id`),
                CONSTRAINT `uq_stars_31_3` UNIQUE (`class_id`, `game_id`),
                CONSTRAINT `uq_stars_31_4` UNIQUE (`class_id`, `transaction_id`),
                CONSTRAINT `fk_stars_31_1` FOREIGN KEY (`class_id`) REFERENCES `stars_classes` (`class_id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT `fk_stars_31_2` FOREIGN KEY (`class_id`, `game_id`, `student_id`, `week_id`) REFERENCES `stars_firefly_games` (`class_id`, `id`, `student_id`, `week_id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT `fk_stars_31_3` FOREIGN KEY (`class_id`, `transaction_id`, `student_id`) REFERENCES `stars_transactions` (`class_id`, `id`, `student_id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT `ck_stars_31_1` CHECK (points IN (1,2))
            ){$options}
            SQL);
        DB::statement('CREATE INDEX `ix_stars_31_1` ON `stars_firefly_rewards` (`class_id`, `week_id`, `student_id`)');
        DB::statement('CREATE INDEX `ix_stars_31_2` ON `stars_firefly_rewards` (`class_id`, `game_id`, `student_id`, `week_id`)');
        DB::statement('CREATE INDEX `ix_stars_31_3` ON `stars_firefly_rewards` (`class_id`, `transaction_id`, `student_id`)');

        DB::statement(<<<SQL
            CREATE TABLE `stars_firefly_records` (
                `id` {$id},
                `class_id` BIGINT UNSIGNED NOT NULL,
                `student_id` BIGINT UNSIGNED NOT NULL,
                `game_id` BIGINT UNSIGNED NOT NULL,
                `best_length` INT UNSIGNED NOT NULL,
                `games_completed` INT UNSIGNED NOT NULL,
                `improvements` INT UNSIGNED NOT NULL,
                `achieved_at` DATETIME(6) NOT NULL,
                `created_at` DATETIME(6) NOT NULL,
                `updated_at` DATETIME(6) NOT NULL,
                CONSTRAINT `uq_stars_32_1` UNIQUE (`class_id`, `id`),
                CONSTRAINT `uq_stars_32_2` UNIQUE (`class_id`, `student_id`),
                CONSTRAINT `fk_stars_32_1` FOREIGN KEY (`class_id`) REFERENCES `stars_classes` (`class_id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT `fk_stars_32_2` FOREIGN KEY (`class_id`, `student_id`) REFERENCES `stars_memberships` (`class_id`, `student_id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT `fk_stars_32_3` FOREIGN KEY (`class_id`, `game_id`, `student_id`) REFERENCES `stars_firefly_games` (`class_id`, `id`, `student_id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT `ck_stars_32_1` CHECK (games_completed >= 1 AND improvements < games_completed)
            ){$options}
            SQL);
        DB::statement('CREATE INDEX `ix_stars_32_1` ON `stars_firefly_records` (`class_id`, `game_id`, `student_id`)');

        DB::statement(<<<SQL
            CREATE TABLE `stars_achievement_progress` (
                `id` {$id},
                `class_id` BIGINT UNSIGNED NOT NULL,
                `student_id` BIGINT UNSIGNED NOT NULL,
                `badge_no` TINYINT UNSIGNED NOT NULL,
                `scope_key` VARCHAR(64) NOT NULL DEFAULT 'all',
                `current_value` BIGINT UNSIGNED NOT NULL,
                `peak_value` BIGINT UNSIGNED NOT NULL,
                `first_met_at` DATETIME(6) NULL,
                `first_action_id` BIGINT UNSIGNED NULL,
                `last_action_id` BIGINT UNSIGNED NOT NULL,
                `rule_version` SMALLINT UNSIGNED NOT NULL DEFAULT 1,
                `created_at` DATETIME(6) NOT NULL,
                `updated_at` DATETIME(6) NOT NULL,
                CONSTRAINT `uq_stars_33_1` UNIQUE (`class_id`, `id`),
                CONSTRAINT `uq_stars_33_2` UNIQUE (`class_id`, `student_id`, `badge_no`, `scope_key`),
                CONSTRAINT `uq_stars_33_3` UNIQUE (`class_id`, `id`, `student_id`, `badge_no`),
                CONSTRAINT `fk_stars_33_1` FOREIGN KEY (`class_id`) REFERENCES `stars_classes` (`class_id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT `fk_stars_33_2` FOREIGN KEY (`class_id`, `student_id`) REFERENCES `stars_memberships` (`class_id`, `student_id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT `fk_stars_33_3` FOREIGN KEY (`class_id`, `first_action_id`) REFERENCES `stars_actions` (`class_id`, `id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT `fk_stars_33_4` FOREIGN KEY (`class_id`, `last_action_id`) REFERENCES `stars_actions` (`class_id`, `id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT `ck_stars_33_1` CHECK (badge_no BETWEEN 1 AND 30),
                CONSTRAINT `ck_stars_33_2` CHECK (peak_value >= current_value)
            ){$options}
            SQL);
        DB::statement('CREATE INDEX `ix_stars_33_1` ON `stars_achievement_progress` (`class_id`, `badge_no`, `first_met_at`)');
        DB::statement('CREATE INDEX `ix_stars_33_2` ON `stars_achievement_progress` (`class_id`, `first_action_id`)');
        DB::statement('CREATE INDEX `ix_stars_33_3` ON `stars_achievement_progress` (`class_id`, `last_action_id`)');

        DB::statement(<<<SQL
            CREATE TABLE `stars_achievement_awards` (
                `id` {$id},
                `class_id` BIGINT UNSIGNED NOT NULL,
                `student_id` BIGINT UNSIGNED NOT NULL,
                `badge_no` TINYINT UNSIGNED NOT NULL,
                `progress_id` BIGINT UNSIGNED NOT NULL,
                `action_id` BIGINT UNSIGNED NOT NULL,
                `earned_at` DATETIME(6) NOT NULL,
                `granted_at` DATETIME(6) NOT NULL,
                `rewards_json` JSON NOT NULL,
                `created_at` DATETIME(6) NOT NULL,
                CONSTRAINT `uq_stars_34_1` UNIQUE (`class_id`, `id`),
                CONSTRAINT `uq_stars_34_2` UNIQUE (`class_id`, `student_id`, `badge_no`),
                CONSTRAINT `uq_stars_34_3` UNIQUE (`class_id`, `progress_id`),
                CONSTRAINT `fk_stars_34_1` FOREIGN KEY (`class_id`) REFERENCES `stars_classes` (`class_id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT `fk_stars_34_2` FOREIGN KEY (`class_id`, `student_id`) REFERENCES `stars_memberships` (`class_id`, `student_id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT `fk_stars_34_3` FOREIGN KEY (`class_id`, `progress_id`, `student_id`, `badge_no`) REFERENCES `stars_achievement_progress` (`class_id`, `id`, `student_id`, `badge_no`) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT `fk_stars_34_4` FOREIGN KEY (`class_id`, `action_id`) REFERENCES `stars_actions` (`class_id`, `id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT `ck_stars_34_1` CHECK (badge_no BETWEEN 1 AND 30)
            ){$options}
            SQL);
        DB::statement('CREATE INDEX `ix_stars_34_1` ON `stars_achievement_awards` (`class_id`, `student_id`, `granted_at`)');
        DB::statement('CREATE INDEX `ix_stars_34_2` ON `stars_achievement_awards` (`class_id`, `progress_id`, `student_id`, `badge_no`)');
        DB::statement('CREATE INDEX `ix_stars_34_3` ON `stars_achievement_awards` (`class_id`, `action_id`)');

        Schema::create('queue_stars_jobs', function ($table) {
            $table->bigIncrements('id');
            $table->string('queue')->index();
            $table->longText('payload');
            $table->unsignedTinyInteger('attempts');
            $table->unsignedInteger('reserved_at')->nullable();
            $table->unsignedInteger('available_at');
            $table->unsignedInteger('created_at');
        });
    }

    public function down(): void
    {
        foreach (['queue_stars_jobs', 'stars_firefly_games', 'stars_profile_changes', 'stars_game_weeks', 'stars_achievement_progress'] as $table) {
            if (DB::table($table)->exists()) {
                throw new RuntimeException('Cannot remove populated Stars Mini tables.');
            }
        }
        Schema::dropIfExists('queue_stars_jobs');
        Schema::dropIfExists('stars_achievement_awards');
        Schema::dropIfExists('stars_achievement_progress');
        Schema::dropIfExists('stars_firefly_records');
        Schema::dropIfExists('stars_firefly_rewards');
        Schema::dropIfExists('stars_firefly_games');
        Schema::dropIfExists('stars_game_weeks');
        Schema::dropIfExists('stars_profile_changes');
    }
};
