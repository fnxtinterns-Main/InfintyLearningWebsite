-- ==============================================================================
-- Infinity Learning — Performance Indexes Migration (#3)
-- Safe to run manually on production MySQL/MariaDB.
-- Verify existing indexes first: SHOW INDEX FROM <table>;
-- ==============================================================================

CREATE INDEX IF NOT EXISTS idx_qb_school_subj_created
    ON question_bank (school_id, subject_id, created_at);

CREATE INDEX IF NOT EXISTS idx_ae_course_slot_status
    ON aiverse_enrollments (course_id, batch_slot, status);

CREATE INDEX IF NOT EXISTS idx_as_student_submitted
    ON assessment_submissions (student_user_id, submitted_at);

CREATE INDEX IF NOT EXISTS idx_pr_user_created
    ON privacy_requests (user_id, created_at);

CREATE INDEX IF NOT EXISTS idx_ssb_student_year
    ON student_season_badges (student_user_id, season_year);
