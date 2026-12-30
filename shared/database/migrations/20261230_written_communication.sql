-- ==============================================================================
-- QuizWiz — Independent Written Communication Assessment (Group C)
-- Safe & idempotent for MariaDB/MySQL. Does not modify NATT tables.
-- ==============================================================================

CREATE TABLE IF NOT EXISTS wc_assessments (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    school_id BIGINT UNSIGNED NULL,
    title VARCHAR(200) NOT NULL,
    target_group VARCHAR(60) NOT NULL DEFAULT 'Group C',
    total_marks DECIMAL(6,2) NOT NULL DEFAULT 100.00,
    duration_minutes INT UNSIGNED NOT NULL DEFAULT 90,
    sections_json LONGTEXT NOT NULL,
    status ENUM('draft','published','archived') NOT NULL DEFAULT 'published',
    created_by BIGINT UNSIGNED NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX idx_wc_assess_school (school_id, status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS wc_questions (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    assessment_id BIGINT UNSIGNED NOT NULL,
    section_key VARCHAR(50) NOT NULL,
    question_type ENUM('mcq','descriptive') NOT NULL DEFAULT 'mcq',
    question_subtype VARCHAR(80) NOT NULL DEFAULT 'general',
    prompt_text TEXT NOT NULL,
    passage_text LONGTEXT NULL,
    options_json LONGTEXT NULL,
    correct_answer TEXT NULL,
    max_marks DECIMAL(5,2) NOT NULL DEFAULT 1.00,
    word_limit_min INT UNSIGNED NULL,
    word_limit_max INT UNSIGNED NULL,
    sort_order INT UNSIGNED NOT NULL DEFAULT 0,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_wc_q_assess_sec (assessment_id, section_key, sort_order),
    CONSTRAINT fk_wc_q_assess FOREIGN KEY (assessment_id) REFERENCES wc_assessments(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS wc_attempts (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    assessment_id BIGINT UNSIGNED NOT NULL,
    student_user_id BIGINT UNSIGNED NOT NULL,
    school_id BIGINT UNSIGNED NULL,
    status ENUM('in_progress','pending_review','evaluated') NOT NULL DEFAULT 'in_progress',
    started_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    submitted_at DATETIME NULL,
    objective_score DECIMAL(6,2) NOT NULL DEFAULT 0.00,
    descriptive_suggested_score DECIMAL(6,2) NOT NULL DEFAULT 0.00,
    descriptive_final_score DECIMAL(6,2) NULL,
    total_score DECIMAL(6,2) NULL,
    overall_percentage DECIMAL(5,2) NULL,
    performance_band VARCHAR(40) NULL,
    teacher_feedback TEXT NULL,
    reviewed_by BIGINT UNSIGNED NULL,
    reviewed_at DATETIME NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX idx_wc_att_student (student_user_id, created_at),
    INDEX idx_wc_att_school_status (school_id, status),
    CONSTRAINT fk_wc_att_assess FOREIGN KEY (assessment_id) REFERENCES wc_assessments(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS wc_answers (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    attempt_id BIGINT UNSIGNED NOT NULL,
    question_id BIGINT UNSIGNED NOT NULL,
    section_key VARCHAR(50) NOT NULL,
    student_answer LONGTEXT NULL,
    is_flagged TINYINT(1) NOT NULL DEFAULT 0,
    is_correct TINYINT(1) NULL,
    is_unanswered TINYINT(1) NOT NULL DEFAULT 1,
    objective_marks DECIMAL(5,2) NOT NULL DEFAULT 0.00,
    suggested_rubric_json LONGTEXT NULL,
    suggested_marks DECIMAL(5,2) NULL,
    final_marks DECIMAL(5,2) NULL,
    evaluator_notes TEXT NULL,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uk_wc_ans_att_q (attempt_id, question_id),
    INDEX idx_wc_ans_attempt (attempt_id),
    CONSTRAINT fk_wc_ans_att FOREIGN KEY (attempt_id) REFERENCES wc_attempts(id) ON DELETE CASCADE,
    CONSTRAINT fk_wc_ans_q FOREIGN KEY (question_id) REFERENCES wc_questions(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
