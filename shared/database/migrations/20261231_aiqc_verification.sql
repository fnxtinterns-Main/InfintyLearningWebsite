-- AIQC 2027 Manual Purchase Verification, Entitlement & Championship Scoring Migration
-- Safe and repeatable (CREATE TABLE IF NOT EXISTS).

CREATE TABLE IF NOT EXISTS aiqc_verifications (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    student_user_id BIGINT UNSIGNED NOT NULL,
    school_id BIGINT UNSIGNED NULL,
    full_name VARCHAR(150) NOT NULL,
    aiqc_registration_id VARCHAR(100) NOT NULL,
    order_reference VARCHAR(120) NOT NULL,
    purchase_date DATE NOT NULL,
    aiqc_email VARCHAR(190) NULL,
    aiqc_mobile VARCHAR(30) NULL,
    remarks TEXT NULL,
    status ENUM('pending_review','under_review','additional_info_required','approved','rejected','suspended') NOT NULL DEFAULT 'pending_review',
    admin_notes TEXT NULL,
    decision_reason TEXT NULL,
    reviewed_by BIGINT UNSIGNED NULL,
    reviewed_at DATETIME NULL,
    approved_by BIGINT UNSIGNED NULL,
    approved_at DATETIME NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uk_aiqc_student (student_user_id),
    UNIQUE KEY uk_aiqc_order_ref (order_reference),
    UNIQUE KEY uk_aiqc_reg_id (aiqc_registration_id),
    INDEX idx_aiqc_status (status),
    CONSTRAINT fk_aiqc_ver_user FOREIGN KEY (student_user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS aiqc_verification_documents (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    verification_id BIGINT UNSIGNED NOT NULL,
    student_user_id BIGINT UNSIGNED NOT NULL,
    storage_path VARCHAR(255) NOT NULL,
    original_name VARCHAR(255) NOT NULL,
    mime_type VARCHAR(100) NOT NULL,
    file_size INT UNSIGNED NOT NULL DEFAULT 0,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_aiqc_doc_ver (verification_id),
    INDEX idx_aiqc_doc_student (student_user_id),
    CONSTRAINT fk_aiqc_doc_ver FOREIGN KEY (verification_id) REFERENCES aiqc_verifications(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS aiqc_verification_history (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    verification_id BIGINT UNSIGNED NOT NULL,
    actor_user_id BIGINT UNSIGNED NOT NULL,
    actor_role VARCHAR(40) NOT NULL,
    from_status VARCHAR(40) NULL,
    to_status VARCHAR(40) NOT NULL,
    notes TEXT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_aiqc_hist_ver (verification_id, id),
    CONSTRAINT fk_aiqc_hist_ver FOREIGN KEY (verification_id) REFERENCES aiqc_verifications(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS aiqc_review_actions (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    verification_id BIGINT UNSIGNED NOT NULL,
    admin_user_id BIGINT UNSIGNED NOT NULL,
    action ENUM('mark_under_review','request_info','approve','reject','suspend','reinstate') NOT NULL,
    reason TEXT NULL,
    verification_source VARCHAR(190) NULL,
    ip_address VARCHAR(45) NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_aiqc_act_ver (verification_id, id),
    CONSTRAINT fk_aiqc_act_ver FOREIGN KEY (verification_id) REFERENCES aiqc_verifications(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS aiqc_entitlements (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    student_user_id BIGINT UNSIGNED NOT NULL,
    verification_id BIGINT UNSIGNED NOT NULL,
    championship_code VARCHAR(40) NOT NULL DEFAULT 'AIQC_2027',
    order_reference VARCHAR(120) NOT NULL,
    aiqc_registration_id VARCHAR(100) NOT NULL,
    status ENUM('active','suspended','revoked') NOT NULL DEFAULT 'active',
    activated_by BIGINT UNSIGNED NOT NULL,
    activated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uk_ent_student_champ (student_user_id, championship_code),
    UNIQUE KEY uk_ent_order_champ (order_reference, championship_code),
    UNIQUE KEY uk_ent_reg_champ (aiqc_registration_id, championship_code),
    INDEX idx_ent_status (championship_code, status),
    CONSTRAINT fk_ent_user FOREIGN KEY (student_user_id) REFERENCES users(id) ON DELETE CASCADE,
    CONSTRAINT fk_ent_ver FOREIGN KEY (verification_id) REFERENCES aiqc_verifications(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS aiqc_entitlement_history (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    entitlement_id BIGINT UNSIGNED NOT NULL,
    actor_user_id BIGINT UNSIGNED NOT NULL,
    from_status VARCHAR(40) NULL,
    to_status VARCHAR(40) NOT NULL,
    reason TEXT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_ent_hist_ent (entitlement_id, id),
    CONSTRAINT fk_ent_hist_ent FOREIGN KEY (entitlement_id) REFERENCES aiqc_entitlements(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS aiqc_championship_scores (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    student_user_id BIGINT UNSIGNED NOT NULL,
    entitlement_id BIGINT UNSIGNED NOT NULL,
    championship_code VARCHAR(40) NOT NULL DEFAULT 'AIQC_2027',
    quiz_mode ENUM('daily','weekly') NOT NULL,
    period_key VARCHAR(20) NOT NULL,
    correct_count INT UNSIGNED NOT NULL DEFAULT 0,
    wrong_count INT UNSIGNED NOT NULL DEFAULT 0,
    unanswered_count INT UNSIGNED NOT NULL DEFAULT 0,
    points_awarded INT NOT NULL DEFAULT 0,
    accuracy_pct DECIMAL(5,2) NOT NULL DEFAULT 0.00,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uk_aiqc_score_period (student_user_id, championship_code, quiz_mode, period_key),
    INDEX idx_aiqc_score_lb (championship_code, points_awarded, accuracy_pct),
    CONSTRAINT fk_score_user FOREIGN KEY (student_user_id) REFERENCES users(id) ON DELETE CASCADE,
    CONSTRAINT fk_score_ent FOREIGN KEY (entitlement_id) REFERENCES aiqc_entitlements(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
