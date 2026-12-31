-- Configurable Accounts/Admin Receipt Copy Email, Statutory Tax Config, and Admin Email Tracking
-- Safe and repeatable.

ALTER TABLE aiqc_pricing_config
    ADD COLUMN IF NOT EXISTS accounts_email VARCHAR(190) NULL AFTER gst_bps,
    ADD COLUMN IF NOT EXISTS seller_legal_name VARCHAR(190) NULL AFTER accounts_email,
    ADD COLUMN IF NOT EXISTS seller_gstin VARCHAR(20) NULL AFTER seller_legal_name,
    ADD COLUMN IF NOT EXISTS seller_state_code VARCHAR(10) NULL AFTER seller_gstin,
    ADD COLUMN IF NOT EXISTS tax_supply_mode ENUM('unconfigured','intra_state_cgst_sgst','inter_state_igst') NOT NULL DEFAULT 'unconfigured' AFTER seller_state_code;

ALTER TABLE course_purchases
    ADD COLUMN IF NOT EXISTS admin_email_status ENUM('pending','sent','failed','skipped') NOT NULL DEFAULT 'pending' AFTER email_last_error,
    ADD COLUMN IF NOT EXISTS admin_email_sent_at DATETIME NULL AFTER admin_email_status,
    ADD COLUMN IF NOT EXISTS admin_email_attempts INT UNSIGNED NOT NULL DEFAULT 0 AFTER admin_email_sent_at,
    ADD COLUMN IF NOT EXISTS admin_email_last_error VARCHAR(255) NULL AFTER admin_email_attempts;
