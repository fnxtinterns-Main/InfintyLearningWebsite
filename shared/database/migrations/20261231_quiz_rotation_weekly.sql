-- AIQC 2027 Quiz Question Management, Active-Course Exclusion, Shuffled-Deck Rotation & Weekly Quizzes
-- Safe and repeatable (CREATE TABLE IF NOT EXISTS).

CREATE TABLE IF NOT EXISTS question_sets (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    title VARCHAR(180) NOT NULL,
    description TEXT NULL,
    status ENUM('draft','published','archived') NOT NULL DEFAULT 'published',
    created_by BIGINT UNSIGNED NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS question_set_items (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    question_set_id BIGINT UNSIGNED NOT NULL,
    question_id BIGINT UNSIGNED NOT NULL,
    sort_order INT UNSIGNED NOT NULL DEFAULT 0,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uk_qsi_set_q (question_set_id, question_id),
    INDEX idx_qsi_q (question_id),
    CONSTRAINT fk_qsi_set FOREIGN KEY (question_set_id) REFERENCES question_sets(id) ON DELETE CASCADE,
    CONSTRAINT fk_qsi_q FOREIGN KEY (question_id) REFERENCES question_bank(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS course_question_sets (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    course_id INT(11) UNSIGNED NOT NULL,
    question_set_id BIGINT UNSIGNED NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uk_cqs_course_set (course_id, question_set_id),
    INDEX idx_cqs_set (question_set_id),
    CONSTRAINT fk_cqs_course FOREIGN KEY (course_id) REFERENCES aiverse_courses(id) ON DELETE CASCADE,
    CONSTRAINT fk_cqs_set FOREIGN KEY (question_set_id) REFERENCES question_sets(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS quizwiz_weekly_quizzes (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    week_key VARCHAR(20) NOT NULL,
    title VARCHAR(200) NOT NULL,
    description TEXT NULL,
    required_question_count INT UNSIGNED NOT NULL DEFAULT 10,
    status ENUM('draft','published','closed') NOT NULL DEFAULT 'draft',
    available_from DATETIME NULL,
    available_until DATETIME NULL,
    attempt_started_count INT UNSIGNED NOT NULL DEFAULT 0,
    created_by BIGINT UNSIGNED NOT NULL,
    published_by BIGINT UNSIGNED NULL,
    published_at DATETIME NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uk_weekly_week_key (week_key),
    INDEX idx_weekly_status (status, available_from, available_until)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS quizwiz_weekly_quiz_questions (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    weekly_quiz_id BIGINT UNSIGNED NOT NULL,
    question_id BIGINT UNSIGNED NOT NULL,
    sort_order INT UNSIGNED NOT NULL DEFAULT 0,
    UNIQUE KEY uk_wqq_pair (weekly_quiz_id, question_id),
    INDEX idx_wqq_q (question_id),
    CONSTRAINT fk_wqq_quiz FOREIGN KEY (weekly_quiz_id) REFERENCES quizwiz_weekly_quizzes(id) ON DELETE CASCADE,
    CONSTRAINT fk_wqq_q FOREIGN KEY (question_id) REFERENCES question_bank(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS quizwiz_weekly_corrections (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    weekly_quiz_id BIGINT UNSIGNED NOT NULL,
    admin_user_id BIGINT UNSIGNED NOT NULL,
    reason TEXT NOT NULL,
    previous_question_ids_json TEXT NOT NULL,
    new_question_ids_json TEXT NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_wqc_quiz (weekly_quiz_id),
    CONSTRAINT fk_wqc_quiz FOREIGN KEY (weekly_quiz_id) REFERENCES quizwiz_weekly_quizzes(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS quizwiz_student_daily_quizzes (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    student_user_id BIGINT UNSIGNED NOT NULL,
    period_key VARCHAR(20) NOT NULL,
    cycle_number INT UNSIGNED NOT NULL DEFAULT 1,
    question_count INT UNSIGNED NOT NULL DEFAULT 10,
    status ENUM('active','completed') NOT NULL DEFAULT 'active',
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    completed_at DATETIME NULL,
    UNIQUE KEY uk_sdq_student_period (student_user_id, period_key),
    INDEX idx_sdq_student (student_user_id, created_at),
    CONSTRAINT fk_sdq_user FOREIGN KEY (student_user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS quizwiz_student_daily_quiz_questions (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    daily_quiz_id BIGINT UNSIGNED NOT NULL,
    question_id BIGINT UNSIGNED NOT NULL,
    sort_order INT UNSIGNED NOT NULL DEFAULT 0,
    UNIQUE KEY uk_sdqq_pair (daily_quiz_id, question_id),
    INDEX idx_sdqq_q (question_id),
    CONSTRAINT fk_sdqq_quiz FOREIGN KEY (daily_quiz_id) REFERENCES quizwiz_student_daily_quizzes(id) ON DELETE CASCADE,
    CONSTRAINT fk_sdqq_q FOREIGN KEY (question_id) REFERENCES question_bank(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS quizwiz_question_rotations (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    student_user_id BIGINT UNSIGNED NOT NULL,
    quiz_mode ENUM('daily','weekly') NOT NULL DEFAULT 'daily',
    cycle_number INT UNSIGNED NOT NULL DEFAULT 1,
    question_id BIGINT UNSIGNED NOT NULL,
    daily_quiz_id BIGINT UNSIGNED NULL,
    drawn_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uk_rot_student_mode_cycle_q (student_user_id, quiz_mode, cycle_number, question_id),
    INDEX idx_rot_lookup (student_user_id, quiz_mode, cycle_number),
    CONSTRAINT fk_rot_user FOREIGN KEY (student_user_id) REFERENCES users(id) ON DELETE CASCADE,
    CONSTRAINT fk_rot_q FOREIGN KEY (question_id) REFERENCES question_bank(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
