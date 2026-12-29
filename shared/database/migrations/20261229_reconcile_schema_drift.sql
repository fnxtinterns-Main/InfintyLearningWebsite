-- ==============================================================================
-- FutureNxt — Schema Drift Reconciliation Migration
-- Safe & idempotent for MariaDB 10.x+ on both fresh and pre-existing databases.
-- Preserves all existing rows and indexes.
-- ==============================================================================

ALTER TABLE fnx_employees
    ADD COLUMN IF NOT EXISTS password_salt VARCHAR(64) NULL AFTER password_hash,
    ADD COLUMN IF NOT EXISTS manager_id BIGINT UNSIGNED NULL AFTER role;

CREATE INDEX IF NOT EXISTS idx_manager ON fnx_employees (manager_id);

ALTER TABLE fnx_tasks
    ADD COLUMN IF NOT EXISTS due_time TIME NULL DEFAULT '18:00:00' AFTER due_date,
    ADD COLUMN IF NOT EXISTS reminder_sent_at DATETIME NULL AFTER approved_at;

CREATE TABLE IF NOT EXISTS fnx_notices (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    title VARCHAR(255) NOT NULL,
    category ENUM('holiday', 'event', 'notice', 'urgent', 'policy') NOT NULL DEFAULT 'notice',
    target_audience ENUM('all', 'employees', 'interns', 'managers') NOT NULL DEFAULT 'all',
    content TEXT NOT NULL,
    notice_date DATE NOT NULL,
    is_pinned TINYINT(1) NOT NULL DEFAULT 0,
    status ENUM('published', 'archived') NOT NULL DEFAULT 'published',
    created_by BIGINT UNSIGNED NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX idx_date (notice_date),
    INDEX idx_category (category),
    INDEX idx_status (status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
