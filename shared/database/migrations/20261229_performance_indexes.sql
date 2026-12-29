-- ==============================================================================
-- Infinity Learning — Performance Indexes Migration (#3)
-- Safe to run manually on production MySQL/MariaDB.
-- Verify existing indexes first: SHOW INDEX FROM <table>;
-- ==============================================================================

CREATE INDEX IF NOT EXISTS idx_qb_school_subj_created
    ON question_bank (school_id, subject_id, created_at);

CREATE TABLE IF NOT EXISTS `aiverse_enrollments` (
    `id` int(11) UNSIGNED NOT NULL AUTO_INCREMENT,
    `student_user_id` bigint(20) UNSIGNED NOT NULL,
    `course_id` int(11) UNSIGNED NOT NULL,
    `fee_id` bigint(20) UNSIGNED DEFAULT NULL,
    `status` enum('pending','active','completed','cancelled') NOT NULL DEFAULT 'active',
    `notes` text DEFAULT NULL,
    `batch_slot` varchar(64) DEFAULT NULL,
    `created_at` datetime DEFAULT current_timestamp(),
    `updated_at` datetime DEFAULT current_timestamp() ON UPDATE current_timestamp(),
    PRIMARY KEY (`id`),
    KEY `idx_ae_student` (`student_user_id`),
    KEY `idx_ae_course` (`course_id`),
    KEY `idx_ae_fee` (`fee_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE `aiverse_enrollments`
    ADD COLUMN IF NOT EXISTS `batch_slot` varchar(64) DEFAULT NULL AFTER `notes`;

CREATE INDEX IF NOT EXISTS idx_ae_course_slot_status
    ON aiverse_enrollments (course_id, batch_slot, status);

CREATE INDEX IF NOT EXISTS idx_as_student_submitted
    ON assessment_submissions (student_user_id, submitted_at);

CREATE INDEX IF NOT EXISTS idx_pr_user_created
    ON privacy_requests (user_id, created_at);

CREATE TABLE IF NOT EXISTS `student_season_badges` (
    `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT,
    `student_user_id` bigint(20) UNSIGNED NOT NULL,
    `badge_key` varchar(64) NOT NULL,
    `season_year` int(10) UNSIGNED DEFAULT NULL,
    `equipped` tinyint(1) NOT NULL DEFAULT 0,
    `awarded_at` datetime NOT NULL DEFAULT current_timestamp(),
    PRIMARY KEY (`id`),
    UNIQUE KEY `uk_ssb_user_badge` (`student_user_id`, `badge_key`),
    KEY `idx_ssb_user` (`student_user_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE INDEX IF NOT EXISTS idx_ssb_student_year
    ON student_season_badges (student_user_id, season_year);
