-- ============================================================================
-- INFINITY LEARNING: FIX ASSESSMENT STATUS ENUM & HARDEN PAYMENT WEBHOOK
-- Migration Date: 2026-11-30
-- ============================================================================

-- 1. Fix assessment_submissions status enum to include 'in_progress'
ALTER TABLE `assessment_submissions` 
    MODIFY COLUMN `status` ENUM('in_progress','submitted','evaluated','late') NOT NULL DEFAULT 'in_progress';

-- 2. Ensure started_at column exists in assessment_submissions
ALTER TABLE `assessment_submissions` 
    ADD COLUMN IF NOT EXISTS `started_at` DATETIME DEFAULT NULL AFTER `status`;

-- 3. Ensure receipt and notes exist in payment_transactions
ALTER TABLE `payment_transactions` 
    ADD COLUMN IF NOT EXISTS `receipt` VARCHAR(100) DEFAULT NULL AFTER `status`;

-- 4. Ensure unique composite index on assessment_id + student_user_id
ALTER TABLE `assessment_submissions` 
    ADD UNIQUE KEY IF NOT EXISTS `uk_as_assessment_student` (`assessment_id`, `student_user_id`);
