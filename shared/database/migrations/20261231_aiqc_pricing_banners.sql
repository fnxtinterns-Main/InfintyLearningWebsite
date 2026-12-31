-- AIQC 2027 Official Pricing (Integer Paise), First-1000 Promotional Allocator & Course Banners
-- Safe and repeatable (CREATE TABLE IF NOT EXISTS).

CREATE TABLE IF NOT EXISTS aiqc_pricing_config (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    config_key VARCHAR(40) NOT NULL,
    monthly_base_paise INT UNSIGNED NOT NULL DEFAULT 10000,
    annual_original_paise INT UNSIGNED NOT NULL DEFAULT 200000,
    annual_intro_discount_paise INT UNSIGNED NOT NULL DEFAULT 150000,
    annual_intro_base_paise INT UNSIGNED NOT NULL DEFAULT 50000,
    annual_regular_discount_paise INT UNSIGNED NOT NULL DEFAULT 80000,
    annual_regular_base_paise INT UNSIGNED NOT NULL DEFAULT 120000,
    promo_limit INT UNSIGNED NOT NULL DEFAULT 1000,
    promo_enabled TINYINT(1) NOT NULL DEFAULT 1,
    gst_bps INT UNSIGNED NOT NULL DEFAULT 1800,
    updated_by BIGINT UNSIGNED NULL,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uk_apc_key (config_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS aiqc_pricing_audit (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    config_key VARCHAR(40) NOT NULL,
    admin_user_id BIGINT UNSIGNED NOT NULL,
    previous_json TEXT NOT NULL,
    new_json TEXT NOT NULL,
    reason VARCHAR(255) NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_apa_key (config_key, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS aiqc_promo_allocations (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    slot_number INT UNSIGNED NULL,
    student_user_id BIGINT UNSIGNED NOT NULL,
    order_id VARCHAR(150) NOT NULL,
    purchase_id BIGINT UNSIGNED NULL,
    tier ENUM('intro_500','regular_1200') NOT NULL DEFAULT 'intro_500',
    status ENUM('reserved','consumed','released') NOT NULL DEFAULT 'reserved',
    expires_at DATETIME NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uk_apa_order (order_id),
    UNIQUE KEY uk_apa_slot (slot_number),
    INDEX idx_apa_status_tier (status, tier, expires_at),
    INDEX idx_apa_student (student_user_id),
    CONSTRAINT fk_apa_student FOREIGN KEY (student_user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS course_banner_history (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    course_id INT(11) UNSIGNED NOT NULL,
    previous_banner_path VARCHAR(255) NULL,
    new_banner_path VARCHAR(255) NULL,
    action ENUM('upload','replace','remove') NOT NULL,
    admin_user_id BIGINT UNSIGNED NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_cbh_course (course_id, id),
    CONSTRAINT fk_cbh_course FOREIGN KEY (course_id) REFERENCES aiverse_courses(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
