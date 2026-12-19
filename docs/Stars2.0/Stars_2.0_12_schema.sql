-- Stars 2.0 | 12 | Reference DDL for Laravel migrations | MySQL / MariaDB InnoDB
-- For an isolated empty test database only. Do not import into cherry.camp.
-- Host user, Sanctum and Wheel references require repository inspection (see section 12).
-- Test CHECK enforcement and match native key types on the target database first.

-- Клас, доступ та повтори

-- Клас і призначений учитель CherryCamp. bot_key є відкритим ідентифікатором конфігурації бота.
CREATE TABLE `stars_classes` (
  `class_id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `code` VARCHAR(40) NOT NULL,
  `name` VARCHAR(100) NOT NULL,
  `teacher_user_id` BIGINT UNSIGNED NOT NULL,
  `timezone` VARCHAR(48) NOT NULL DEFAULT 'Europe/Kyiv',
  `bot_key` VARCHAR(48) NOT NULL,
  `is_active` TINYINT UNSIGNED NOT NULL DEFAULT 1,
  `roster_version` INT UNSIGNED NOT NULL DEFAULT 1,
  `created_at` DATETIME(6) NOT NULL,
  `updated_at` DATETIME(6) NOT NULL,
  PRIMARY KEY (`class_id`),
  UNIQUE KEY `uq_stars_01_1` (`code`),
  UNIQUE KEY `uq_stars_01_2` (`bot_key`),
  KEY `ix_stars_01_1` (`teacher_user_id`, `is_active`),
  CONSTRAINT `ck_stars_01_1` CHECK (is_active IN (0, 1))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Сталий id, поточний клас, приватна і публічна назви. Баланс знаковий.
CREATE TABLE `stars_students` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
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
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_stars_02_1` (`class_id`, `id`),
  UNIQUE KEY `uq_stars_02_2` (`telegram_id`),
  KEY `ix_stars_02_1` (`class_id`, `is_active`, `id`),
  CONSTRAINT `fk_stars_02_1` FOREIGN KEY (`class_id`) REFERENCES `stars_classes` (`class_id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `ck_stars_02_1` CHECK (is_active IN (0, 1)),
  CONSTRAINT `ck_stars_02_2` CHECK (notify_awards IN (0, 1)),
  CONSTRAINT `ck_stars_02_3` CHECK (notify_tickets IN (0, 1))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Історичний зв’язок учня з класом. Єдина точка прив’язки глобального id учня до даних класу.
CREATE TABLE `stars_memberships` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `class_id` BIGINT UNSIGNED NOT NULL,
  `student_id` BIGINT UNSIGNED NOT NULL,
  `joined_at` DATETIME(6) NOT NULL,
  `left_at` DATETIME(6) NULL,
  `human_external_id` VARCHAR(100) NULL,
  `created_at` DATETIME(6) NOT NULL,
  `updated_at` DATETIME(6) NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_stars_03_1` (`class_id`, `id`),
  UNIQUE KEY `uq_stars_03_2` (`class_id`, `student_id`),
  UNIQUE KEY `uq_stars_03_3` (`class_id`, `human_external_id`),
  KEY `ix_stars_03_1` (`class_id`, `left_at`, `student_id`),
  KEY `ix_stars_03_2` (`student_id`),
  CONSTRAINT `fk_stars_03_1` FOREIGN KEY (`class_id`) REFERENCES `stars_classes` (`class_id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `fk_stars_03_2` FOREIGN KEY (`student_id`) REFERENCES `stars_students` (`id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `ck_stars_03_1` CHECK (left_at IS NULL OR left_at >= joined_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Одноразові підготовлені коди. Заміна зберігає факт відкликання попереднього коду.
CREATE TABLE `stars_activation_codes` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `class_id` BIGINT UNSIGNED NOT NULL,
  `student_id` BIGINT UNSIGNED NOT NULL,
  `code_digest` BINARY(32) NOT NULL,
  `used_at` DATETIME(6) NULL,
  `revoked_at` DATETIME(6) NULL,
  `expires_at` DATETIME(6) NULL,
  `created_at` DATETIME(6) NOT NULL,
  `updated_at` DATETIME(6) NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_stars_04_1` (`class_id`, `id`),
  UNIQUE KEY `uq_stars_04_2` (`code_digest`),
  KEY `ix_stars_04_1` (`class_id`, `student_id`, `used_at`, `revoked_at`),
  CONSTRAINT `fk_stars_04_1` FOREIGN KEY (`class_id`) REFERENCES `stars_classes` (`class_id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `fk_stars_04_2` FOREIGN KEY (`class_id`, `student_id`) REFERENCES `stars_memberships` (`class_id`, `student_id`) ON DELETE RESTRICT ON UPDATE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Зв’язок із токеном Sanctum. Секрет не копіюється. При відкликанні зв’язок зберігається в аудиті.
CREATE TABLE `stars_sync_tokens` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `class_id` BIGINT UNSIGNED NOT NULL,
  `teacher_user_id` BIGINT UNSIGNED NOT NULL,
  `sanctum_token_id` BIGINT UNSIGNED NULL,
  `revoked_at` DATETIME(6) NULL,
  `created_at` DATETIME(6) NOT NULL,
  `updated_at` DATETIME(6) NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_stars_05_1` (`class_id`, `id`),
  UNIQUE KEY `uq_stars_05_2` (`sanctum_token_id`),
  KEY `ix_stars_05_1` (`class_id`, `teacher_user_id`, `revoked_at`),
  CONSTRAINT `fk_stars_05_1` FOREIGN KEY (`class_id`) REFERENCES `stars_classes` (`class_id`) ON DELETE RESTRICT ON UPDATE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Серверна сесія Mini App із захистом від повторного використання підписаних даних.
CREATE TABLE `stars_mini_sessions` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `class_id` BIGINT UNSIGNED NOT NULL,
  `student_id` BIGINT UNSIGNED NOT NULL,
  `init_hash` BINARY(32) NOT NULL,
  `token_hash` BINARY(32) NOT NULL,
  `auth_version` INT UNSIGNED NOT NULL,
  `expires_at` DATETIME(6) NOT NULL,
  `revoked_at` DATETIME(6) NULL,
  `created_at` DATETIME(6) NOT NULL,
  `updated_at` DATETIME(6) NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_stars_06_1` (`class_id`, `id`),
  UNIQUE KEY `uq_stars_06_2` (`token_hash`),
  UNIQUE KEY `uq_stars_06_3` (`class_id`, `init_hash`),
  KEY `ix_stars_06_1` (`class_id`, `student_id`, `expires_at`),
  KEY `ix_stars_06_2` (`expires_at`),
  CONSTRAINT `fk_stars_06_1` FOREIGN KEY (`class_id`) REFERENCES `stars_classes` (`class_id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `fk_stars_06_2` FOREIGN KEY (`class_id`, `student_id`) REFERENCES `stars_memberships` (`class_id`, `student_id`) ON DELETE RESTRICT ON UPDATE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Ідентифікатор обробленого webhook без сирого повідомлення.
CREATE TABLE `stars_bot_updates` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `class_id` BIGINT UNSIGNED NOT NULL,
  `update_id` BIGINT UNSIGNED NOT NULL,
  `processed_at` DATETIME(6) NOT NULL,
  `created_at` DATETIME(6) NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_stars_07_1` (`class_id`, `id`),
  UNIQUE KEY `uq_stars_07_2` (`class_id`, `update_id`),
  CONSTRAINT `fk_stars_07_1` FOREIGN KEY (`class_id`) REFERENCES `stars_classes` (`class_id`) ON DELETE RESTRICT ON UPDATE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Ключ повтору й журнал дій. У результаті тільки безпечні посилання, суми та статуси.
CREATE TABLE `stars_actions` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `class_id` BIGINT UNSIGNED NOT NULL,
  `actor_kind` VARCHAR(16) NOT NULL,
  `actor_key` VARCHAR(64) NOT NULL,
  `operation` VARCHAR(48) NOT NULL,
  `request_key` BINARY(32) NOT NULL,
  `payload_hash` BINARY(32) NOT NULL,
  `result_json` JSON NULL,
  `performed_at` DATETIME(6) NOT NULL,
  `created_at` DATETIME(6) NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_stars_08_1` (`class_id`, `id`),
  UNIQUE KEY `uq_stars_08_2` (`class_id`, `actor_kind`, `actor_key`, `operation`, `request_key`),
  KEY `ix_stars_08_1` (`class_id`, `operation`, `performed_at`),
  KEY `ix_stars_08_2` (`class_id`, `performed_at`, `id`),
  CONSTRAINT `fk_stars_08_1` FOREIGN KEY (`class_id`) REFERENCES `stars_classes` (`class_id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `ck_stars_08_1` CHECK (actor_kind IN ('admin', 'student', 'bot', 'extension', 'system'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Семестри, події й облік зірок

-- Початок періоду Stars. Кінець визначається наступним початком, до переходу діє дедлайн обміну.
CREATE TABLE `stars_semesters` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `class_id` BIGINT UNSIGNED NOT NULL,
  `name` VARCHAR(100) NOT NULL,
  `starts_at` DATETIME(6) NOT NULL,
  `created_at` DATETIME(6) NOT NULL,
  `updated_at` DATETIME(6) NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_stars_09_1` (`class_id`, `id`),
  UNIQUE KEY `uq_stars_09_2` (`class_id`, `starts_at`),
  CONSTRAINT `fk_stars_09_1` FOREIGN KEY (`class_id`) REFERENCES `stars_classes` (`class_id`) ON DELETE RESTRICT ON UPDATE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Один захід Колеса на семестр. Захід належить класу Stars.
CREATE TABLE `stars_wheel_events` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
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
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_stars_10_1` (`class_id`, `id`),
  UNIQUE KEY `uq_stars_10_2` (`class_id`, `semester_id`),
  UNIQUE KEY `uq_stars_10_3` (`native_wheel_key`),
  UNIQUE KEY `uq_stars_10_4` (`class_id`, `finish_action_id`),
  KEY `ix_stars_10_1` (`class_id`, `status`, `wheel_starts_at`),
  CONSTRAINT `fk_stars_10_1` FOREIGN KEY (`class_id`) REFERENCES `stars_classes` (`class_id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `fk_stars_10_2` FOREIGN KEY (`class_id`, `semester_id`) REFERENCES `stars_semesters` (`class_id`, `id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `fk_stars_10_3` FOREIGN KEY (`class_id`, `finish_action_id`) REFERENCES `stars_actions` (`class_id`, `id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `ck_stars_10_1` CHECK (status IN ('draft', 'planned', 'live', 'finished'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Єдине вікно «Обмін зірками» всередині заходу. Фактичну доступність рахуємо за часом.
CREATE TABLE `stars_exchanges` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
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
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_stars_11_1` (`class_id`, `id`),
  UNIQUE KEY `uq_stars_11_2` (`class_id`, `event_id`),
  UNIQUE KEY `uq_stars_11_3` (`class_id`, `next_semester_id`),
  KEY `ix_stars_11_1` (`status`, `closes_at`),
  KEY `ix_stars_11_2` (`status`, `remind_at`),
  KEY `ix_stars_11_3` (`class_id`, `status`, `opens_at`),
  CONSTRAINT `fk_stars_11_1` FOREIGN KEY (`class_id`) REFERENCES `stars_classes` (`class_id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `fk_stars_11_2` FOREIGN KEY (`class_id`, `event_id`) REFERENCES `stars_wheel_events` (`class_id`, `id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `fk_stars_11_3` FOREIGN KEY (`class_id`, `next_semester_id`) REFERENCES `stars_semesters` (`class_id`, `id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `ck_stars_11_1` CHECK (status IN ('draft', 'scheduled', 'closed')),
  CONSTRAINT `ck_stars_11_2` CHECK (opens_at < closes_at),
  CONSTRAINT `ck_stars_11_3` CHECK (remind_at < closes_at),
  CONSTRAINT `ck_stars_11_4` CHECK (ticket_price > 0),
  CONSTRAINT `ck_stars_11_5` CHECK ((status = 'closed' AND closed_at IS NOT NULL AND next_semester_id IS NOT NULL) OR (status <> 'closed' AND closed_at IS NULL AND next_semester_id IS NULL))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Незмінні проведення. Окремі зміни балансу, семестрового права та заробітку за весь час.
CREATE TABLE `stars_transactions` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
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
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_stars_12_1` (`class_id`, `id`),
  UNIQUE KEY `uq_stars_12_2` (`class_id`, `business_key`),
  UNIQUE KEY `uq_stars_12_3` (`class_id`, `id`, `student_id`),
  KEY `ix_stars_12_1` (`class_id`, `student_id`, `semester_id`, `posted_at`, `id`),
  KEY `ix_stars_12_2` (`class_id`, `student_id`, `limit_semester_id`),
  KEY `ix_stars_12_3` (`class_id`, `student_id`, `posted_at`, `id`),
  KEY `ix_stars_12_4` (`class_id`, `action_id`, `student_id`),
  KEY `ix_stars_12_5` (`class_id`, `semester_id`),
  KEY `ix_stars_12_6` (`class_id`, `limit_semester_id`),
  KEY `ix_stars_12_7` (`class_id`, `origin_id`, `student_id`),
  CONSTRAINT `fk_stars_12_1` FOREIGN KEY (`class_id`) REFERENCES `stars_classes` (`class_id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `fk_stars_12_2` FOREIGN KEY (`class_id`, `student_id`) REFERENCES `stars_memberships` (`class_id`, `student_id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `fk_stars_12_3` FOREIGN KEY (`class_id`, `semester_id`) REFERENCES `stars_semesters` (`class_id`, `id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `fk_stars_12_4` FOREIGN KEY (`class_id`, `limit_semester_id`) REFERENCES `stars_semesters` (`class_id`, `id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `fk_stars_12_5` FOREIGN KEY (`class_id`, `action_id`) REFERENCES `stars_actions` (`class_id`, `id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `fk_stars_12_6` FOREIGN KEY (`class_id`, `origin_id`, `student_id`) REFERENCES `stars_transactions` (`class_id`, `id`, `student_id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `ck_stars_12_1` CHECK (delta <> 0),
  CONSTRAINT `ck_stars_12_2` CHECK (kind IN ('human', 'human_adjust', 'manual', 'ticket', 'ticket_void', 'ticket_return', 'shop', 'shop_return', 'firefly', 'wheel_stars'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Імпорт HUMAN

-- Семестр HUMAN та версія правил зіставлення. Не залежить від дати Колеса.
CREATE TABLE `stars_human_terms` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `class_id` BIGINT UNSIGNED NOT NULL,
  `year_start` SMALLINT UNSIGNED NOT NULL,
  `term_no` TINYINT UNSIGNED NOT NULL,
  `config_version` INT UNSIGNED NOT NULL DEFAULT 1,
  `sync_version` BIGINT UNSIGNED NOT NULL DEFAULT 0,
  `published_at` DATETIME(6) NULL,
  `published_action_id` BIGINT UNSIGNED NULL,
  `created_at` DATETIME(6) NOT NULL,
  `updated_at` DATETIME(6) NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_stars_13_1` (`class_id`, `id`),
  UNIQUE KEY `uq_stars_13_2` (`class_id`, `year_start`, `term_no`),
  KEY `ix_stars_13_1` (`class_id`, `published_action_id`),
  CONSTRAINT `fk_stars_13_1` FOREIGN KEY (`class_id`) REFERENCES `stars_classes` (`class_id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `fk_stars_13_2` FOREIGN KEY (`class_id`, `published_action_id`) REFERENCES `stars_actions` (`class_id`, `id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `ck_stars_13_1` CHECK (term_no IN (1, 2))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Один перемикач на курс для всіх підгруп. subject_key об’єднує підтверджений предмет між семестрами.
CREATE TABLE `stars_human_courses` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `class_id` BIGINT UNSIGNED NOT NULL,
  `term_id` BIGINT UNSIGNED NOT NULL,
  `course_code` VARCHAR(96) NOT NULL,
  `subject_key` VARCHAR(64) NOT NULL,
  `title` VARCHAR(160) NOT NULL,
  `is_enabled` TINYINT UNSIGNED NOT NULL DEFAULT 1,
  `created_at` DATETIME(6) NOT NULL,
  `updated_at` DATETIME(6) NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_stars_14_1` (`class_id`, `id`),
  UNIQUE KEY `uq_stars_14_2` (`class_id`, `term_id`, `course_code`),
  UNIQUE KEY `uq_stars_14_3` (`class_id`, `id`, `term_id`),
  KEY `ix_stars_14_1` (`class_id`, `term_id`, `is_enabled`),
  KEY `ix_stars_14_2` (`class_id`, `subject_key`, `term_id`),
  CONSTRAINT `fk_stars_14_1` FOREIGN KEY (`class_id`) REFERENCES `stars_classes` (`class_id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `fk_stars_14_2` FOREIGN KEY (`class_id`, `term_id`) REFERENCES `stars_human_terms` (`class_id`, `id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `ck_stars_14_1` CHECK (is_enabled IN (0, 1))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Очікувані предмети конкретного учня, включно з порожніми послідовностями.
CREATE TABLE `stars_human_roster` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `class_id` BIGINT UNSIGNED NOT NULL,
  `term_id` BIGINT UNSIGNED NOT NULL,
  `student_id` BIGINT UNSIGNED NOT NULL,
  `course_id` BIGINT UNSIGNED NOT NULL,
  `subgroup` VARCHAR(64) NOT NULL DEFAULT '',
  `is_expected` TINYINT UNSIGNED NOT NULL DEFAULT 1,
  `created_at` DATETIME(6) NOT NULL,
  `updated_at` DATETIME(6) NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_stars_15_1` (`class_id`, `id`),
  UNIQUE KEY `uq_stars_15_2` (`class_id`, `term_id`, `student_id`, `course_id`, `subgroup`),
  KEY `ix_stars_15_1` (`class_id`, `course_id`, `term_id`),
  KEY `ix_stars_15_2` (`class_id`, `student_id`),
  CONSTRAINT `fk_stars_15_1` FOREIGN KEY (`class_id`) REFERENCES `stars_classes` (`class_id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `fk_stars_15_2` FOREIGN KEY (`class_id`, `student_id`) REFERENCES `stars_memberships` (`class_id`, `student_id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `fk_stars_15_3` FOREIGN KEY (`class_id`, `course_id`, `term_id`) REFERENCES `stars_human_courses` (`class_id`, `id`, `term_id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `ck_stars_15_1` CHECK (is_expected IN (0, 1))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Один запуск розширення або імпорту файлу. Повтор повертає збережений підсумок.
CREATE TABLE `stars_human_runs` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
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
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_stars_16_1` (`class_id`, `id`),
  UNIQUE KEY `uq_stars_16_2` (`class_id`, `run_uuid`),
  UNIQUE KEY `uq_stars_16_3` (`class_id`, `id`, `term_id`),
  UNIQUE KEY `uq_stars_16_4` (`class_id`, `action_id`),
  KEY `ix_stars_16_1` (`class_id`, `term_id`, `status`, `received_at`),
  CONSTRAINT `fk_stars_16_1` FOREIGN KEY (`class_id`) REFERENCES `stars_classes` (`class_id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `fk_stars_16_2` FOREIGN KEY (`class_id`, `term_id`) REFERENCES `stars_human_terms` (`class_id`, `id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `fk_stars_16_3` FOREIGN KEY (`class_id`, `action_id`) REFERENCES `stars_actions` (`class_id`, `id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `ck_stars_16_1` CHECK (status IN ('rejected', 'review', 'preview', 'applied', 'superseded'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Повний знімок зміненої послідовності одного учня за період. Для нульової різниці немає проведення.
CREATE TABLE `stars_human_revisions` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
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
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_stars_17_1` (`class_id`, `id`),
  UNIQUE KEY `uq_stars_17_2` (`class_id`, `run_id`, `student_id`),
  UNIQUE KEY `uq_stars_17_3` (`class_id`, `id`, `term_id`),
  UNIQUE KEY `uq_stars_17_4` (`class_id`, `id`, `term_id`, `student_id`),
  UNIQUE KEY `uq_stars_17_5` (`class_id`, `transaction_id`),
  KEY `ix_stars_17_1` (`class_id`, `student_id`, `term_id`, `status`, `id`),
  KEY `ix_stars_17_2` (`class_id`, `run_id`, `term_id`),
  KEY `ix_stars_17_3` (`class_id`, `previous_id`, `term_id`, `student_id`),
  KEY `ix_stars_17_4` (`class_id`, `transaction_id`, `student_id`),
  KEY `ix_stars_17_5` (`class_id`, `decision_action_id`),
  CONSTRAINT `fk_stars_17_1` FOREIGN KEY (`class_id`) REFERENCES `stars_classes` (`class_id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `fk_stars_17_2` FOREIGN KEY (`class_id`, `student_id`) REFERENCES `stars_memberships` (`class_id`, `student_id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `fk_stars_17_3` FOREIGN KEY (`class_id`, `run_id`, `term_id`) REFERENCES `stars_human_runs` (`class_id`, `id`, `term_id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `fk_stars_17_4` FOREIGN KEY (`class_id`, `previous_id`, `term_id`, `student_id`) REFERENCES `stars_human_revisions` (`class_id`, `id`, `term_id`, `student_id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `fk_stars_17_5` FOREIGN KEY (`class_id`, `transaction_id`, `student_id`) REFERENCES `stars_transactions` (`class_id`, `id`, `student_id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `fk_stars_17_6` FOREIGN KEY (`class_id`, `decision_action_id`) REFERENCES `stars_actions` (`class_id`, `id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `ck_stars_17_1` CHECK (status IN ('preview', 'pending', 'deferred', 'confirmed', 'superseded')),
  CONSTRAINT `ck_stars_17_2` CHECK (streak_points IN (0, 5))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Позиція в конкретному знімку, зліва направо. Повторні значення не зливаються.
CREATE TABLE `stars_human_grades` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `class_id` BIGINT UNSIGNED NOT NULL,
  `revision_id` BIGINT UNSIGNED NOT NULL,
  `term_id` BIGINT UNSIGNED NOT NULL,
  `course_id` BIGINT UNSIGNED NOT NULL,
  `subgroup` VARCHAR(64) NOT NULL DEFAULT '',
  `ordinal` INT UNSIGNED NOT NULL,
  `mark_kind` VARCHAR(8) NOT NULL,
  `mark` TINYINT UNSIGNED NULL,
  `created_at` DATETIME(6) NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_stars_18_1` (`class_id`, `id`),
  UNIQUE KEY `uq_stars_18_2` (`class_id`, `revision_id`, `course_id`, `subgroup`, `ordinal`),
  KEY `ix_stars_18_1` (`class_id`, `course_id`, `term_id`),
  KEY `ix_stars_18_2` (`class_id`, `revision_id`, `term_id`),
  CONSTRAINT `fk_stars_18_1` FOREIGN KEY (`class_id`) REFERENCES `stars_classes` (`class_id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `fk_stars_18_2` FOREIGN KEY (`class_id`, `revision_id`, `term_id`) REFERENCES `stars_human_revisions` (`class_id`, `id`, `term_id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `fk_stars_18_3` FOREIGN KEY (`class_id`, `course_id`, `term_id`) REFERENCES `stars_human_courses` (`class_id`, `id`, `term_id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `ck_stars_18_1` CHECK (ordinal >= 1),
  CONSTRAINT `ck_stars_18_2` CHECK ((mark_kind = 'number' AND mark IS NOT NULL AND mark BETWEEN 1 AND 12) OR (mark_kind IN ('na','empty') AND mark IS NULL))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Каталог, Колесо й оформлення

-- Спільні колекції предметів класу. Строк продажу зберігається для сезонної колекції.
CREATE TABLE `stars_collections` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `class_id` BIGINT UNSIGNED NOT NULL,
  `code` VARCHAR(64) NOT NULL,
  `name` VARCHAR(120) NOT NULL,
  `kind` VARCHAR(24) NOT NULL,
  `cover_path` VARCHAR(255) NULL,
  `starts_at` DATETIME(6) NULL,
  `ends_at` DATETIME(6) NULL,
  `created_at` DATETIME(6) NOT NULL,
  `updated_at` DATETIME(6) NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_stars_19_1` (`class_id`, `id`),
  UNIQUE KEY `uq_stars_19_2` (`class_id`, `code`),
  KEY `ix_stars_19_1` (`class_id`, `kind`, `starts_at`, `ends_at`),
  CONSTRAINT `fk_stars_19_1` FOREIGN KEY (`class_id`) REFERENCES `stars_classes` (`class_id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `ck_stars_19_1` CHECK (kind IN ('starter', 'permanent', 'seasonal', 'wheel', 'achievement')),
  CONSTRAINT `ck_stars_19_2` CHECK (ends_at IS NULL OR starts_at IS NULL OR starts_at < ends_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Єдиний довідник цифрових предметів класу. Прихований приз має channel=wheel і порожню ціну.
CREATE TABLE `stars_items` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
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
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_stars_20_1` (`class_id`, `id`),
  UNIQUE KEY `uq_stars_20_2` (`class_id`, `sku`),
  KEY `ix_stars_20_1` (`class_id`, `channel`, `is_active`, `slot`),
  KEY `ix_stars_20_2` (`class_id`, `collection_id`, `slot`),
  CONSTRAINT `fk_stars_20_1` FOREIGN KEY (`class_id`) REFERENCES `stars_classes` (`class_id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `fk_stars_20_2` FOREIGN KEY (`class_id`, `collection_id`) REFERENCES `stars_collections` (`class_id`, `id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `ck_stars_20_1` CHECK (slot IN ('avatar', 'frame', 'background', 'title')),
  CONSTRAINT `ck_stars_20_2` CHECK (channel IN ('starter', 'shop', 'wheel', 'achievement')),
  CONSTRAINT `ck_stars_20_3` CHECK ((channel = 'shop' AND base_price IS NOT NULL AND base_price > 0) OR (channel = 'starter' AND base_price IS NOT NULL AND base_price = 0) OR (channel IN ('wheel','achievement') AND base_price IS NULL)),
  CONSTRAINT `ck_stars_20_4` CHECK (slot <> 'title' OR channel = 'achievement'),
  CONSTRAINT `ck_stars_20_5` CHECK (is_active IN (0, 1))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Одна спільна пропозиція. Для випадкової знижки результат вибору записується один раз.
CREATE TABLE `stars_discounts` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `class_id` BIGINT UNSIGNED NOT NULL,
  `item_id` BIGINT UNSIGNED NULL,
  `mode` VARCHAR(12) NOT NULL,
  `percent_off` TINYINT UNSIGNED NULL,
  `starts_at` DATETIME(6) NOT NULL,
  `ends_at` DATETIME(6) NOT NULL,
  `status` VARCHAR(12) NOT NULL,
  `action_id` BIGINT UNSIGNED NOT NULL,
  `created_at` DATETIME(6) NOT NULL,
  `updated_at` DATETIME(6) NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_stars_21_1` (`class_id`, `id`),
  UNIQUE KEY `uq_stars_21_2` (`class_id`, `starts_at`),
  UNIQUE KEY `uq_stars_21_3` (`class_id`, `action_id`),
  KEY `ix_stars_21_1` (`class_id`, `status`, `starts_at`, `ends_at`),
  KEY `ix_stars_21_2` (`class_id`, `item_id`, `starts_at`),
  CONSTRAINT `fk_stars_21_1` FOREIGN KEY (`class_id`) REFERENCES `stars_classes` (`class_id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `fk_stars_21_2` FOREIGN KEY (`class_id`, `item_id`) REFERENCES `stars_items` (`class_id`, `id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `fk_stars_21_3` FOREIGN KEY (`class_id`, `action_id`) REFERENCES `stars_actions` (`class_id`, `id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `ck_stars_21_1` CHECK (mode IN ('manual', 'random')),
  CONSTRAINT `ck_stars_21_2` CHECK (status IN ('scheduled', 'skipped', 'cancelled')),
  CONSTRAINT `ck_stars_21_3` CHECK (starts_at < ends_at),
  CONSTRAINT `ck_stars_21_4` CHECK ((status = 'skipped' AND item_id IS NULL AND percent_off IS NULL) OR (item_id IS NOT NULL AND percent_off IS NOT NULL AND percent_off IN (10,20,30)))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Проведення shop є заголовком замовлення. Рядки зберігають ціни, знижку й посилання на повернення.
CREATE TABLE `stars_order_lines` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `class_id` BIGINT UNSIGNED NOT NULL,
  `student_id` BIGINT UNSIGNED NOT NULL,
  `transaction_id` BIGINT UNSIGNED NOT NULL,
  `item_id` BIGINT UNSIGNED NOT NULL,
  `discount_id` BIGINT UNSIGNED NULL,
  `base_price` INT UNSIGNED NOT NULL,
  `percent_off` TINYINT UNSIGNED NOT NULL,
  `paid_price` INT UNSIGNED NOT NULL,
  `refund_id` BIGINT UNSIGNED NULL,
  `created_at` DATETIME(6) NOT NULL,
  `updated_at` DATETIME(6) NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_stars_22_1` (`class_id`, `id`),
  UNIQUE KEY `uq_stars_22_2` (`class_id`, `transaction_id`, `item_id`),
  UNIQUE KEY `uq_stars_22_3` (`class_id`, `id`, `student_id`, `item_id`),
  KEY `ix_stars_22_1` (`class_id`, `student_id`, `item_id`),
  KEY `ix_stars_22_2` (`class_id`, `refund_id`, `student_id`),
  KEY `ix_stars_22_3` (`class_id`, `transaction_id`, `student_id`),
  KEY `ix_stars_22_4` (`class_id`, `item_id`),
  KEY `ix_stars_22_5` (`class_id`, `discount_id`),
  CONSTRAINT `fk_stars_22_1` FOREIGN KEY (`class_id`) REFERENCES `stars_classes` (`class_id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `fk_stars_22_2` FOREIGN KEY (`class_id`, `student_id`) REFERENCES `stars_memberships` (`class_id`, `student_id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `fk_stars_22_3` FOREIGN KEY (`class_id`, `transaction_id`, `student_id`) REFERENCES `stars_transactions` (`class_id`, `id`, `student_id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `fk_stars_22_4` FOREIGN KEY (`class_id`, `item_id`) REFERENCES `stars_items` (`class_id`, `id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `fk_stars_22_5` FOREIGN KEY (`class_id`, `discount_id`) REFERENCES `stars_discounts` (`class_id`, `id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `fk_stars_22_6` FOREIGN KEY (`class_id`, `refund_id`, `student_id`) REFERENCES `stars_transactions` (`class_id`, `id`, `student_id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `ck_stars_22_1` CHECK (percent_off IN (0,10,20,30)),
  CONSTRAINT `ck_stars_22_2` CHECK (paid_price > 0 AND paid_price <= base_price)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Фізичні призи використовують stars_product_allocations. Для них remaining_qty завжди NULL.
CREATE TABLE `stars_wheel_prizes` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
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
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_stars_23_1` (`class_id`, `id`),
  UNIQUE KEY `uq_stars_23_2` (`class_id`, `event_id`, `prize_key`),
  UNIQUE KEY `uq_stars_23_3` (`class_id`, `event_id`, `native_prize_key`),
  UNIQUE KEY `uq_stars_23_4` (`class_id`, `event_id`, `id`),
  KEY `ix_stars_23_1` (`class_id`, `event_id`, `is_enabled`),
  CONSTRAINT `fk_stars_23_1` FOREIGN KEY (`class_id`) REFERENCES `stars_classes` (`class_id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `fk_stars_23_2` FOREIGN KEY (`class_id`, `event_id`) REFERENCES `stars_wheel_events` (`class_id`, `id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `ck_stars_23_1` CHECK (kind IN ('physical', 'stars', 'chest')),
  CONSTRAINT `ck_stars_23_2` CHECK ((kind = 'stars' AND stars_amount IS NOT NULL AND stars_amount IN (30,50,100)) OR (kind <> 'stars' AND stars_amount IS NULL)),
  CONSTRAINT `ck_stars_23_3` CHECK (remaining_qty IS NULL OR remaining_qty >= 0),
  CONSTRAINT `ck_stars_23_4` CHECK ((kind = 'physical' AND native_prize_key IS NOT NULL AND remaining_qty IS NULL) OR (kind <> 'physical' AND native_prize_key IS NULL AND remaining_qty IS NOT NULL)),
  CONSTRAINT `ck_stars_23_5` CHECK (is_enabled IN (0, 1))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Склад скрині. Кількості та ваги на предмет відсутні.
CREATE TABLE `stars_chest_items` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `class_id` BIGINT UNSIGNED NOT NULL,
  `event_id` BIGINT UNSIGNED NOT NULL,
  `prize_id` BIGINT UNSIGNED NOT NULL,
  `item_id` BIGINT UNSIGNED NOT NULL,
  `created_at` DATETIME(6) NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_stars_24_1` (`class_id`, `id`),
  UNIQUE KEY `uq_stars_24_2` (`class_id`, `event_id`, `prize_id`, `item_id`),
  KEY `ix_stars_24_1` (`class_id`, `item_id`),
  CONSTRAINT `fk_stars_24_1` FOREIGN KEY (`class_id`) REFERENCES `stars_classes` (`class_id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `fk_stars_24_2` FOREIGN KEY (`class_id`, `event_id`, `prize_id`) REFERENCES `stars_wheel_prizes` (`class_id`, `event_id`, `id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `fk_stars_24_3` FOREIGN KEY (`class_id`, `item_id`) REFERENCES `stars_items` (`class_id`, `id`) ON DELETE RESTRICT ON UPDATE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Окремий номер на кожен квиток. Можливі кілька квитків за одне списання, одне повернення на квиток.
CREATE TABLE `stars_tickets` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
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
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_stars_25_1` (`class_id`, `id`),
  UNIQUE KEY `uq_stars_25_2` (`class_id`, `event_id`, `ticket_no`),
  UNIQUE KEY `uq_stars_25_3` (`class_id`, `event_id`, `draw_order`),
  UNIQUE KEY `uq_stars_25_4` (`class_id`, `transaction_id`, `batch_no`),
  UNIQUE KEY `uq_stars_25_5` (`class_id`, `event_id`, `id`, `student_id`),
  UNIQUE KEY `uq_stars_25_6` (`class_id`, `refund_id`),
  KEY `ix_stars_25_1` (`class_id`, `student_id`, `event_id`, `status`),
  KEY `ix_stars_25_2` (`class_id`, `event_id`, `status`, `draw_order`),
  KEY `ix_stars_25_3` (`class_id`, `transaction_id`, `student_id`),
  KEY `ix_stars_25_4` (`class_id`, `refund_id`, `student_id`),
  CONSTRAINT `fk_stars_25_1` FOREIGN KEY (`class_id`) REFERENCES `stars_classes` (`class_id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `fk_stars_25_2` FOREIGN KEY (`class_id`, `event_id`) REFERENCES `stars_wheel_events` (`class_id`, `id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `fk_stars_25_3` FOREIGN KEY (`class_id`, `student_id`) REFERENCES `stars_memberships` (`class_id`, `student_id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `fk_stars_25_4` FOREIGN KEY (`class_id`, `transaction_id`, `student_id`) REFERENCES `stars_transactions` (`class_id`, `id`, `student_id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `fk_stars_25_5` FOREIGN KEY (`class_id`, `refund_id`, `student_id`) REFERENCES `stars_transactions` (`class_id`, `id`, `student_id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `ck_stars_25_1` CHECK (paid_price > 0 AND batch_no > 0 AND ticket_no > 0),
  CONSTRAINT `ck_stars_25_2` CHECK (status IN ('issued', 'current', 'next', 'skipped', 'used', 'voided', 'refunded')),
  CONSTRAINT `ck_stars_25_3` CHECK ((status IN ('voided','refunded') AND refund_id IS NOT NULL) OR (status NOT IN ('voided','refunded') AND refund_id IS NULL))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Серверний виграш, знімок секторів і стан вручення. Один предмет скрині на учня здобувається лише раз.
CREATE TABLE `stars_spins` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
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
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_stars_26_1` (`class_id`, `id`),
  UNIQUE KEY `uq_stars_26_2` (`class_id`, `ticket_id`),
  UNIQUE KEY `uq_stars_26_3` (`class_id`, `action_id`),
  UNIQUE KEY `uq_stars_26_4` (`class_id`, `transaction_id`),
  UNIQUE KEY `uq_stars_26_5` (`class_id`, `claim_action_id`),
  UNIQUE KEY `uq_stars_26_6` (`class_id`, `student_id`, `item_id`),
  UNIQUE KEY `uq_stars_26_7` (`class_id`, `id`, `student_id`, `item_id`),
  KEY `ix_stars_26_1` (`class_id`, `event_id`, `decided_at`),
  KEY `ix_stars_26_2` (`class_id`, `event_id`, `claimed_at`),
  KEY `ix_stars_26_3` (`class_id`, `student_id`, `decided_at`),
  KEY `ix_stars_26_4` (`class_id`, `event_id`, `ticket_id`, `student_id`),
  KEY `ix_stars_26_5` (`class_id`, `event_id`, `prize_id`),
  KEY `ix_stars_26_6` (`class_id`, `event_id`, `prize_id`, `item_id`),
  KEY `ix_stars_26_7` (`class_id`, `transaction_id`, `student_id`),
  CONSTRAINT `fk_stars_26_1` FOREIGN KEY (`class_id`) REFERENCES `stars_classes` (`class_id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `fk_stars_26_2` FOREIGN KEY (`class_id`, `event_id`, `ticket_id`, `student_id`) REFERENCES `stars_tickets` (`class_id`, `event_id`, `id`, `student_id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `fk_stars_26_3` FOREIGN KEY (`class_id`, `event_id`, `prize_id`) REFERENCES `stars_wheel_prizes` (`class_id`, `event_id`, `id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `fk_stars_26_4` FOREIGN KEY (`class_id`, `event_id`, `prize_id`, `item_id`) REFERENCES `stars_chest_items` (`class_id`, `event_id`, `prize_id`, `item_id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `fk_stars_26_5` FOREIGN KEY (`class_id`, `transaction_id`, `student_id`) REFERENCES `stars_transactions` (`class_id`, `id`, `student_id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `fk_stars_26_6` FOREIGN KEY (`class_id`, `action_id`) REFERENCES `stars_actions` (`class_id`, `id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `fk_stars_26_7` FOREIGN KEY (`class_id`, `claim_action_id`) REFERENCES `stars_actions` (`class_id`, `id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `ck_stars_26_1` CHECK (item_id IS NULL OR transaction_id IS NULL),
  CONSTRAINT `ck_stars_26_2` CHECK (claimed_at IS NULL OR shown_at IS NOT NULL)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Поточне право власності на предмет. Після повернення повторна купівля оновлює той самий рядок.
CREATE TABLE `stars_inventory` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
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
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_stars_27_1` (`class_id`, `id`),
  UNIQUE KEY `uq_stars_27_2` (`class_id`, `student_id`, `item_id`),
  UNIQUE KEY `uq_stars_27_3` (`class_id`, `line_id`),
  UNIQUE KEY `uq_stars_27_4` (`class_id`, `spin_id`),
  KEY `ix_stars_27_1` (`class_id`, `student_id`, `revoked_at`),
  KEY `ix_stars_27_2` (`class_id`, `item_id`),
  KEY `ix_stars_27_3` (`class_id`, `action_id`),
  KEY `ix_stars_27_4` (`class_id`, `line_id`, `student_id`, `item_id`),
  KEY `ix_stars_27_5` (`class_id`, `spin_id`, `student_id`, `item_id`),
  CONSTRAINT `fk_stars_27_1` FOREIGN KEY (`class_id`) REFERENCES `stars_classes` (`class_id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `fk_stars_27_2` FOREIGN KEY (`class_id`, `student_id`) REFERENCES `stars_memberships` (`class_id`, `student_id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `fk_stars_27_3` FOREIGN KEY (`class_id`, `item_id`) REFERENCES `stars_items` (`class_id`, `id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `fk_stars_27_4` FOREIGN KEY (`class_id`, `action_id`) REFERENCES `stars_actions` (`class_id`, `id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `fk_stars_27_5` FOREIGN KEY (`class_id`, `line_id`, `student_id`, `item_id`) REFERENCES `stars_order_lines` (`class_id`, `id`, `student_id`, `item_id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `fk_stars_27_6` FOREIGN KEY (`class_id`, `spin_id`, `student_id`, `item_id`) REFERENCES `stars_spins` (`class_id`, `id`, `student_id`, `item_id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `ck_stars_27_1` CHECK ((source = 'shop' AND line_id IS NOT NULL AND spin_id IS NULL) OR (source = 'wheel' AND line_id IS NULL AND spin_id IS NOT NULL) OR (source IN ('starter','achievement') AND line_id IS NULL AND spin_id IS NULL)),
  CONSTRAINT `ck_stars_27_2` CHECK (revoked_at IS NULL OR source = 'shop')
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Перший рядок задає початковий вигляд, останній визначає активний. Кожен запис є повним знімком.
CREATE TABLE `stars_profile_changes` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `class_id` BIGINT UNSIGNED NOT NULL,
  `student_id` BIGINT UNSIGNED NOT NULL,
  `action_id` BIGINT UNSIGNED NOT NULL,
  `reason` VARCHAR(16) NOT NULL,
  `avatar_id` BIGINT UNSIGNED NOT NULL,
  `frame_id` BIGINT UNSIGNED NOT NULL,
  `background_id` BIGINT UNSIGNED NOT NULL,
  `saved_at` DATETIME(6) NOT NULL,
  `created_at` DATETIME(6) NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_stars_28_1` (`class_id`, `id`),
  UNIQUE KEY `uq_stars_28_2` (`class_id`, `student_id`, `action_id`),
  KEY `ix_stars_28_1` (`class_id`, `student_id`, `id`),
  KEY `ix_stars_28_2` (`class_id`, `action_id`),
  KEY `ix_stars_28_3` (`class_id`, `student_id`, `avatar_id`),
  KEY `ix_stars_28_4` (`class_id`, `student_id`, `frame_id`),
  KEY `ix_stars_28_5` (`class_id`, `student_id`, `background_id`),
  CONSTRAINT `fk_stars_28_1` FOREIGN KEY (`class_id`) REFERENCES `stars_classes` (`class_id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `fk_stars_28_2` FOREIGN KEY (`class_id`, `student_id`) REFERENCES `stars_memberships` (`class_id`, `student_id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `fk_stars_28_3` FOREIGN KEY (`class_id`, `action_id`) REFERENCES `stars_actions` (`class_id`, `id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `fk_stars_28_4` FOREIGN KEY (`class_id`, `student_id`, `avatar_id`) REFERENCES `stars_inventory` (`class_id`, `student_id`, `item_id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `fk_stars_28_5` FOREIGN KEY (`class_id`, `student_id`, `frame_id`) REFERENCES `stars_inventory` (`class_id`, `student_id`, `item_id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `fk_stars_28_6` FOREIGN KEY (`class_id`, `student_id`, `background_id`) REFERENCES `stars_inventory` (`class_id`, `student_id`, `item_id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `ck_stars_28_1` CHECK (reason IN ('initial', 'student', 'refund'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Світлячки

-- Місцева дата понеділка. Умови і повідомлення про комбо зберігаються окремо.
CREATE TABLE `stars_game_weeks` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `class_id` BIGINT UNSIGNED NOT NULL,
  `week_start` DATE NOT NULL,
  `multiplier` TINYINT UNSIGNED NOT NULL DEFAULT 1,
  `game_mode` VARCHAR(16) NOT NULL,
  `announce` TINYINT UNSIGNED NOT NULL DEFAULT 0,
  `activated_at` DATETIME(6) NULL,
  `action_id` BIGINT UNSIGNED NULL,
  `created_at` DATETIME(6) NOT NULL,
  `updated_at` DATETIME(6) NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_stars_29_1` (`class_id`, `id`),
  UNIQUE KEY `uq_stars_29_2` (`class_id`, `week_start`),
  KEY `ix_stars_29_1` (`activated_at`, `week_start`),
  KEY `ix_stars_29_2` (`class_id`, `action_id`),
  CONSTRAINT `fk_stars_29_1` FOREIGN KEY (`class_id`) REFERENCES `stars_classes` (`class_id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `fk_stars_29_2` FOREIGN KEY (`class_id`, `action_id`) REFERENCES `stars_actions` (`class_id`, `id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `ck_stars_29_1` CHECK (multiplier IN (1,2)),
  CONSTRAINT `ck_stars_29_2` CHECK (game_mode IN ('active', 'practice', 'paused')),
  CONSTRAINT `ck_stars_29_3` CHECK (announce IN (0, 1))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Спроба та серверний стан поточного рівня. Запис підтвердженого результату зберігаємо для відзнак.
CREATE TABLE `stars_firefly_games` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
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
  `ended_at` DATETIME(6) NULL,
  `prior_record` INT UNSIGNED NULL,
  `improved` TINYINT UNSIGNED NOT NULL DEFAULT 0,
  `created_at` DATETIME(6) NOT NULL,
  `updated_at` DATETIME(6) NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_stars_30_1` (`class_id`, `id`),
  UNIQUE KEY `uq_stars_30_2` (`class_id`, `start_action_id`),
  UNIQUE KEY `uq_stars_30_3` (`class_id`, `id`, `student_id`, `week_id`),
  UNIQUE KEY `uq_stars_30_4` (`class_id`, `id`, `student_id`),
  KEY `ix_stars_30_1` (`class_id`, `student_id`, `status`, `id`),
  KEY `ix_stars_30_2` (`class_id`, `week_id`, `status`),
  KEY `ix_stars_30_3` (`class_id`, `student_id`, `ended_at`, `id`),
  CONSTRAINT `fk_stars_30_1` FOREIGN KEY (`class_id`) REFERENCES `stars_classes` (`class_id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `fk_stars_30_2` FOREIGN KEY (`class_id`, `student_id`) REFERENCES `stars_memberships` (`class_id`, `student_id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `fk_stars_30_3` FOREIGN KEY (`class_id`, `week_id`) REFERENCES `stars_game_weeks` (`class_id`, `id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `fk_stars_30_4` FOREIGN KEY (`class_id`, `start_action_id`) REFERENCES `stars_actions` (`class_id`, `id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `ck_stars_30_1` CHECK (status IN ('playing', 'completed', 'abandoned', 'expired')),
  CONSTRAINT `ck_stars_30_2` CHECK (level_no > 0),
  CONSTRAINT `ck_stars_30_3` CHECK (improved IN (0, 1))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Перший успіх на п’ятому рівні за тиждень. Комбо дає один запис на дві зірки.
CREATE TABLE `stars_firefly_rewards` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `class_id` BIGINT UNSIGNED NOT NULL,
  `student_id` BIGINT UNSIGNED NOT NULL,
  `week_id` BIGINT UNSIGNED NOT NULL,
  `game_id` BIGINT UNSIGNED NOT NULL,
  `transaction_id` BIGINT UNSIGNED NOT NULL,
  `points` TINYINT UNSIGNED NOT NULL,
  `earned_at` DATETIME(6) NOT NULL,
  `created_at` DATETIME(6) NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_stars_31_1` (`class_id`, `id`),
  UNIQUE KEY `uq_stars_31_2` (`class_id`, `student_id`, `week_id`),
  UNIQUE KEY `uq_stars_31_3` (`class_id`, `game_id`),
  UNIQUE KEY `uq_stars_31_4` (`class_id`, `transaction_id`),
  KEY `ix_stars_31_1` (`class_id`, `week_id`, `student_id`),
  KEY `ix_stars_31_2` (`class_id`, `game_id`, `student_id`, `week_id`),
  KEY `ix_stars_31_3` (`class_id`, `transaction_id`, `student_id`),
  CONSTRAINT `fk_stars_31_1` FOREIGN KEY (`class_id`) REFERENCES `stars_classes` (`class_id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `fk_stars_31_2` FOREIGN KEY (`class_id`, `game_id`, `student_id`, `week_id`) REFERENCES `stars_firefly_games` (`class_id`, `id`, `student_id`, `week_id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `fk_stars_31_3` FOREIGN KEY (`class_id`, `transaction_id`, `student_id`) REFERENCES `stars_transactions` (`class_id`, `id`, `student_id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `ck_stars_31_1` CHECK (points IN (1,2))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Особистий рекорд стандартного режиму за весь час. Не обнуляється щотижня.
CREATE TABLE `stars_firefly_records` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `class_id` BIGINT UNSIGNED NOT NULL,
  `student_id` BIGINT UNSIGNED NOT NULL,
  `game_id` BIGINT UNSIGNED NOT NULL,
  `best_length` INT UNSIGNED NOT NULL,
  `games_completed` INT UNSIGNED NOT NULL,
  `improvements` INT UNSIGNED NOT NULL,
  `achieved_at` DATETIME(6) NOT NULL,
  `created_at` DATETIME(6) NOT NULL,
  `updated_at` DATETIME(6) NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_stars_32_1` (`class_id`, `id`),
  UNIQUE KEY `uq_stars_32_2` (`class_id`, `student_id`),
  KEY `ix_stars_32_1` (`class_id`, `game_id`, `student_id`),
  CONSTRAINT `fk_stars_32_1` FOREIGN KEY (`class_id`) REFERENCES `stars_classes` (`class_id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `fk_stars_32_2` FOREIGN KEY (`class_id`, `student_id`) REFERENCES `stars_memberships` (`class_id`, `student_id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `fk_stars_32_3` FOREIGN KEY (`class_id`, `game_id`, `student_id`) REFERENCES `stars_firefly_games` (`class_id`, `id`, `student_id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `ck_stars_32_1` CHECK (games_completed >= 1 AND improvements < games_completed)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Прогрес і видача відзнак

-- Факти прогресу та перше виконання умови. Підтримує перерахунок до фактичного ввімкнення нагород.
CREATE TABLE `stars_achievement_progress` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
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
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_stars_33_1` (`class_id`, `id`),
  UNIQUE KEY `uq_stars_33_2` (`class_id`, `student_id`, `badge_no`, `scope_key`),
  UNIQUE KEY `uq_stars_33_3` (`class_id`, `id`, `student_id`, `badge_no`),
  KEY `ix_stars_33_1` (`class_id`, `badge_no`, `first_met_at`),
  KEY `ix_stars_33_2` (`class_id`, `first_action_id`),
  KEY `ix_stars_33_3` (`class_id`, `last_action_id`),
  CONSTRAINT `fk_stars_33_1` FOREIGN KEY (`class_id`) REFERENCES `stars_classes` (`class_id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `fk_stars_33_2` FOREIGN KEY (`class_id`, `student_id`) REFERENCES `stars_memberships` (`class_id`, `student_id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `fk_stars_33_3` FOREIGN KEY (`class_id`, `first_action_id`) REFERENCES `stars_actions` (`class_id`, `id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `fk_stars_33_4` FOREIGN KEY (`class_id`, `last_action_id`) REFERENCES `stars_actions` (`class_id`, `id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `ck_stars_33_1` CHECK (badge_no BETWEEN 1 AND 30),
  CONSTRAINT `ck_stars_33_2` CHECK (peak_value >= current_value)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Реєстр одноразових видач для оновлення за п. 11.4.1. На старті може бути порожнім.
CREATE TABLE `stars_achievement_awards` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `class_id` BIGINT UNSIGNED NOT NULL,
  `student_id` BIGINT UNSIGNED NOT NULL,
  `badge_no` TINYINT UNSIGNED NOT NULL,
  `progress_id` BIGINT UNSIGNED NOT NULL,
  `action_id` BIGINT UNSIGNED NOT NULL,
  `earned_at` DATETIME(6) NOT NULL,
  `granted_at` DATETIME(6) NOT NULL,
  `rewards_json` JSON NOT NULL,
  `created_at` DATETIME(6) NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_stars_34_1` (`class_id`, `id`),
  UNIQUE KEY `uq_stars_34_2` (`class_id`, `student_id`, `badge_no`),
  UNIQUE KEY `uq_stars_34_3` (`class_id`, `progress_id`),
  KEY `ix_stars_34_1` (`class_id`, `student_id`, `granted_at`),
  KEY `ix_stars_34_2` (`class_id`, `progress_id`, `student_id`, `badge_no`),
  KEY `ix_stars_34_3` (`class_id`, `action_id`),
  CONSTRAINT `fk_stars_34_1` FOREIGN KEY (`class_id`) REFERENCES `stars_classes` (`class_id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `fk_stars_34_2` FOREIGN KEY (`class_id`, `student_id`) REFERENCES `stars_memberships` (`class_id`, `student_id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `fk_stars_34_3` FOREIGN KEY (`class_id`, `progress_id`, `student_id`, `badge_no`) REFERENCES `stars_achievement_progress` (`class_id`, `id`, `student_id`, `badge_no`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `fk_stars_34_4` FOREIGN KEY (`class_id`, `action_id`) REFERENCES `stars_actions` (`class_id`, `id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `ck_stars_34_1` CHECK (badge_no BETWEEN 1 AND 30)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Доставка повідомлень

-- Стійка черга приватних доставок. Ключ об’єднує дайджест, повтори й нагадування.
CREATE TABLE `stars_outbox` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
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
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_stars_35_1` (`class_id`, `id`),
  UNIQUE KEY `uq_stars_35_2` (`class_id`, `student_id`, `delivery_key`),
  UNIQUE KEY `uq_stars_35_3` (`class_id`, `id`, `student_id`),
  KEY `ix_stars_35_1` (`status`, `due_at`, `id`),
  KEY `ix_stars_35_2` (`status`, `lease_until`),
  CONSTRAINT `fk_stars_35_1` FOREIGN KEY (`class_id`) REFERENCES `stars_classes` (`class_id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `fk_stars_35_2` FOREIGN KEY (`class_id`, `student_id`) REFERENCES `stars_memberships` (`class_id`, `student_id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `ck_stars_35_1` CHECK (status IN ('ready', 'sending', 'sent', 'cancelled', 'failed', 'unknown'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Події Mini App і склад повідомлення. Перегляд картки не прибирає окреме нарахування.
CREATE TABLE `stars_notices` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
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
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_stars_36_1` (`class_id`, `id`),
  UNIQUE KEY `uq_stars_36_2` (`class_id`, `student_id`, `notice_key`),
  KEY `ix_stars_36_1` (`class_id`, `student_id`, `visible_at`, `seen_at`),
  KEY `ix_stars_36_2` (`class_id`, `digest_day`, `student_id`, `outbox_id`),
  KEY `ix_stars_36_3` (`class_id`, `action_id`),
  KEY `ix_stars_36_4` (`class_id`, `outbox_id`, `student_id`),
  CONSTRAINT `fk_stars_36_1` FOREIGN KEY (`class_id`) REFERENCES `stars_classes` (`class_id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `fk_stars_36_2` FOREIGN KEY (`class_id`, `student_id`) REFERENCES `stars_memberships` (`class_id`, `student_id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `fk_stars_36_3` FOREIGN KEY (`class_id`, `action_id`) REFERENCES `stars_actions` (`class_id`, `id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `fk_stars_36_4` FOREIGN KEY (`class_id`, `outbox_id`, `student_id`) REFERENCES `stars_outbox` (`class_id`, `id`, `student_id`) ON DELETE RESTRICT ON UPDATE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Окремий склад Stars, міграція 000009
CREATE TABLE stars_products (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
