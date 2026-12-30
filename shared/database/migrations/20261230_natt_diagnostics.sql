-- ==============================================================================
-- QuizWiz — NATT Diagnostic Assessments Table Migration
-- Safe & idempotent for MariaDB/MySQL.
-- ==============================================================================
CREATE TABLE IF NOT EXISTS natt_assessments (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    student_user_id BIGINT UNSIGNED NOT NULL,
    school_id BIGINT UNSIGNED NULL,
    assessment_version VARCHAR(50) NOT NULL DEFAULT 'natt_group_c_v1',
    student_group VARCHAR(60) NOT NULL DEFAULT 'Group C',
    assessed_at DATE NOT NULL,
    scores_json LONGTEXT NOT NULL,
    total_obtained DECIMAL(6,2) NOT NULL,
    overall_percentage DECIMAL(5,2) NOT NULL,
    created_by BIGINT UNSIGNED NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX idx_natt_student_date (student_user_id, assessed_at),
    INDEX idx_natt_school (school_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
