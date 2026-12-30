<?php
declare(strict_types=1);

namespace App;

use InvalidArgumentException;
use PDO;

/**
 * Independent Written Communication Assessment (Group C).
 * Completely separate from NATT (does not alter NATT skills, tables, or scoring).
 */
final class WrittenCommunication
{
    public const ASSESSMENT_NAME = 'Written Communication Assessment';
    public const TARGET_GROUP    = 'Group C';
    public const TOTAL_MARKS     = 100;
    public const DURATION_MINS   = 90;

    public static function getDefaultConfig(): array
    {
        return [
            'title'            => self::ASSESSMENT_NAME,
            'target_group'     => self::TARGET_GROUP,
            'total_marks'      => self::TOTAL_MARKS,
            'duration_minutes' => self::DURATION_MINS,
            'sections'         => [
                'vocabulary' => [
                    'key'       => 'vocabulary',
                    'label'     => 'Vocabulary',
                    'max_marks' => 15,
                    'minutes'   => 10,
                    'keywords'  => ['vocabulary', 'english', 'verbal', 'synonyms', 'antonyms'],
                    'recommendations' => [
                        'Daily vocabulary practice.',
                        'Synonyms and antonyms.',
                        'Contextual word usage.',
                        'Weekly vocabulary tests.',
                    ],
                ],
                'grammar' => [
                    'key'       => 'grammar',
                    'label'     => 'Grammar & Sentence Formation',
                    'max_marks' => 20,
                    'minutes'   => 15,
                    'keywords'  => ['grammar', 'sentence', 'english', 'tenses', 'prepositions'],
                    'recommendations' => [
                        'Daily grammar exercises.',
                        'Sentence correction.',
                        'Tense and preposition practice.',
                        'Weekly grammar assessments.',
                    ],
                ],
                'reading_comprehension' => [
                    'key'       => 'reading_comprehension',
                    'label'     => 'Reading Comprehension',
                    'max_marks' => 15,
                    'minutes'   => 15,
                    'keywords'  => ['reading', 'comprehension', 'passage', 'inference'],
                    'recommendations' => [
                        'Daily passage reading.',
                        'Timed comprehension exercises.',
                        'Inference-based practice.',
                        'Weekly comprehension tests.',
                    ],
                ],
                'written_expression' => [
                    'key'       => 'written_expression',
                    'label'     => 'Written Expression',
                    'max_marks' => 20,
                    'minutes'   => 20,
                    'keywords'  => ['essay', 'writing', 'written', 'paragraph', 'summary'],
                    'recommendations' => [
                        'Three writing exercises per week.',
                        'Essay and paragraph writing.',
                        'Structured writing practice.',
                        'Regular feedback.',
                    ],
                ],
                'practical_communication' => [
                    'key'       => 'practical_communication',
                    'label'     => 'Practical Communication',
                    'max_marks' => 15,
                    'minutes'   => 15,
                    'keywords'  => ['email', 'letter', 'communication', 'correspondence', 'application'],
                    'recommendations' => [
                        'Formal email writing.',
                        'Professional application writing.',
                        'Situational communication exercises.',
                        'Weekly writing assignments.',
                    ],
                ],
                'critical_expression' => [
                    'key'       => 'critical_expression',
                    'label'     => 'Critical Expression',
                    'max_marks' => 15,
                    'minutes'   => 15,
                    'keywords'  => ['critical', 'argument', 'logic', 'reasoning', 'opinion'],
                    'recommendations' => [
                        'Argument development.',
                        'Logical reasoning exercises.',
                        'Opinion-based writing.',
                        'Summarization practice.',
                    ],
                ],
            ],
        ];
    }

    public static function getRubric(): array
    {
        return [
            'grammar_accuracy'       => ['label' => 'Grammar Accuracy',       'weight' => 0.20],
            'vocabulary'             => ['label' => 'Vocabulary',             'weight' => 0.20],
            'clarity_of_expression'  => ['label' => 'Clarity of Expression',  'weight' => 0.25],
            'organization_structure' => ['label' => 'Organization & Structure','weight' => 0.20],
            'relevance_completeness' => ['label' => 'Relevance & Completeness','weight' => 0.15],
        ];
    }

    /**
     * Separate configurable classification system (0–49 Below Average, 50–65 Moderate, 66–85 High, 86–100 Very High).
     */
    public static function classifyScore(float|int $percentage): array
    {
        if (!is_finite((float)$percentage) || $percentage < 0 || $percentage > 100) {
            throw new InvalidArgumentException("Percentage must be between 0 and 100, got: {$percentage}");
        }
        if ($percentage <= 49) {
            return ['band' => 'Below Average', 'color_name' => 'Red',    'hex' => '#DC2626', 'bg_hex' => '#FEE2E2', 'text_hex' => '#991B1B', 'difficulty' => 'easy'];
        }
        if ($percentage <= 65) {
            return ['band' => 'Moderate',      'color_name' => 'Yellow', 'hex' => '#EAB308', 'bg_hex' => '#FEF9C3', 'text_hex' => '#854D0E', 'difficulty' => 'medium'];
        }
        if ($percentage <= 85) {
            return ['band' => 'High',          'color_name' => 'Green',  'hex' => '#16A34A', 'bg_hex' => '#DCFCE7', 'text_hex' => '#166534', 'difficulty' => 'hard'];
        }
        return ['band' => 'Very High', 'color_name' => 'Blue', 'hex' => '#2563EB', 'bg_hex' => '#DBEAFE', 'text_hex' => '#1E40AF', 'difficulty' => 'hard'];
    }

    public static function ensureTables(?PDO $db = null): void
    {
        $pdo = $db ?? Database::connect();
        $pdo->exec("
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
        ");
    }

    /**
     * Evaluate a descriptive answer against the 5-criterion rubric proportionally.
     * Never scores solely on length; checks sentence structure, lexical diversity,
     * relevance keywords from the prompt, and punctuation/capitalization hygiene.
     */
    public static function evaluateDescriptiveResponse(string $prompt, string $response, float $maxMarks, int $minWords = 30): array
    {
        $rubric  = self::getRubric();
        $trimmed = trim($response);
        if ($trimmed === '') {
            $criteria = [];
            foreach ($rubric as $k => $r) {
                $criteria[$k] = [
                    'label'       => $r['label'],
                    'weight'      => $r['weight'],
                    'max_marks'   => round($maxMarks * $r['weight'], 2),
                    'awarded'     => 0.0,
                    'explanation' => 'No response submitted.',
                ];
            }
            return [
                'suggested_marks' => 0.0,
                'max_marks'       => $maxMarks,
                'criteria'        => $criteria,
                'weaknesses'      => ['Unanswered descriptive prompt.'],
                'suggestions'     => ['Provide a structured response addressing all parts of the prompt.'],
            ];
        }

        $words = preg_split('/\s+/u', $trimmed, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $wordCount = count($words);
        $lowerWords = array_map(static fn(string $w): string => mb_strtolower(preg_replace('/[^\p{L}\p{N}]/u', '', $w) ?? ''), $words);
        $lowerWords = array_values(array_filter($lowerWords, static fn(string $w): bool => $w !== ''));
        $uniqueRatio = $wordCount > 0 ? (count(array_unique($lowerWords)) / max(1, count($lowerWords))) : 0.0;

        $sentences = preg_split('/[.!?]+/u', $trimmed, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $sentences = array_values(array_filter(array_map('trim', $sentences), static fn(string $s): bool => $s !== ''));
        $sentenceCount = count($sentences);
        $paragraphs = preg_split('/\R{2,}/u', $trimmed) ?: [$trimmed];
        $paragraphCount = count(array_filter(array_map('trim', $paragraphs), static fn(string $p): bool => $p !== ''));

        // Grammar hygiene indicators (e.g. lowercase sentence starts, repeated consecutive words, missing end punctuation)
        $grammarIssues = [];
        $capIssues = 0;
        foreach ($sentences as $s) {
            if (preg_match('/^[a-z]/u', $s)) {
                $capIssues++;
            }
        }
        if ($capIssues > 0) {
            $grammarIssues[] = 'Some sentences begin without capitalization.';
        }
        if (!preg_match('/[.!?]$/u', $trimmed)) {
            $grammarIssues[] = 'Response ends without terminal punctuation.';
        }
        if (preg_match('/\b(\w+)\s+\1\b/iu', $trimmed)) {
            $grammarIssues[] = 'Contains consecutive repeated words.';
        }

        // Prompt relevance overlap (content words >= 4 chars)
        $promptTokens = preg_split('/\s+/u', mb_strtolower(preg_replace('/[^\p{L}\p{N}\s]/u', ' ', $prompt) ?? ''), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $promptKeywords = array_values(array_unique(array_filter($promptTokens, static fn(string $w): bool => mb_strlen($w) >= 4)));
        $matchedKw = 0;
        foreach ($promptKeywords as $kw) {
            if (str_contains(mb_strtolower($trimmed), $kw)) {
                $matchedKw++;
            }
        }
        $relevanceRatio = count($promptKeywords) > 0 ? min(1.0, ($matchedKw / max(1, min(6, count($promptKeywords))))) : 0.75;

        // Criterion ratios (0.35..0.95)
        $grammarRatio = max(0.35, min(0.95, 0.85 - ($capIssues * 0.12) - (count($grammarIssues) * 0.08)));
        $vocabRatio   = max(0.35, min(0.95, 0.45 + ($uniqueRatio * 0.50)));
        $avgSentLen   = $sentenceCount > 0 ? ($wordCount / $sentenceCount) : $wordCount;
        $clarityRatio = ($sentenceCount >= 2 && $avgSentLen >= 6 && $avgSentLen <= 28) ? 0.82 : ($sentenceCount >= 1 ? 0.62 : 0.40);
        $orgRatio     = ($paragraphCount >= 2 && $sentenceCount >= 3) ? 0.84 : ($sentenceCount >= 2 ? 0.68 : 0.48);
        $relRatio     = max(0.35, min(0.95, 0.40 + ($relevanceRatio * 0.55) + ($wordCount >= $minWords ? 0.05 : -0.10)));

        $ratios = [
            'grammar_accuracy'       => $grammarRatio,
            'vocabulary'             => $vocabRatio,
            'clarity_of_expression'  => $clarityRatio,
            'organization_structure' => $orgRatio,
            'relevance_completeness' => $relRatio,
        ];
        $explanations = [
            'grammar_accuracy'       => empty($grammarIssues) ? 'Generally accurate sentence mechanics and punctuation.' : implode(' ', $grammarIssues),
            'vocabulary'             => $uniqueRatio >= 0.55 ? 'Good lexical variety for the context.' : 'Limited word variety; incorporate more precise vocabulary.',
            'clarity_of_expression'  => $sentenceCount >= 2 ? 'Ideas are readable across clear sentence boundaries.' : 'Break long or single-block thoughts into clearer sentences.',
            'organization_structure' => $paragraphCount >= 2 ? 'Logical paragraphing and flow.' : 'Use distinct paragraphs for introduction, body, and conclusion.',
            'relevance_completeness' => $relevanceRatio >= 0.5 ? 'Addresses key themes from the prompt.' : 'Ensure all prompt requirements and supporting points are covered.',
        ];

        $criteria = [];
        $suggestedTotal = 0.0;
        foreach ($rubric as $k => $meta) {
            $critMax = round($maxMarks * $meta['weight'], 2);
            $awarded = round($critMax * $ratios[$k], 2);
            $suggestedTotal += $awarded;
            $criteria[$k] = [
                'label'       => $meta['label'],
                'weight'      => $meta['weight'],
                'max_marks'   => $critMax,
                'awarded'     => $awarded,
                'explanation' => $explanations[$k],
            ];
        }

        $suggestions = [];
        if ($wordCount < $minWords) {
            $suggestions[] = "Develop your points further (currently {$wordCount} words; aim for at least {$minWords} words with concrete reasoning).";
        }
        if ($paragraphCount < 2) {
            $suggestions[] = 'Structure your response into clear paragraphs (opening, supporting points, conclusion).';
        }
        if (!empty($grammarIssues)) {
            $suggestions[] = 'Proofread sentence openings, repetition, and terminal punctuation.';
        }
        if (empty($suggestions)) {
            $suggestions[] = 'Strong draft; refine transitions and academic phrasing for top-band scores.';
        }

        return [
            'suggested_marks' => min($maxMarks, round($suggestedTotal, 2)),
            'max_marks'       => $maxMarks,
            'word_count'      => $wordCount,
            'criteria'        => $criteria,
            'weaknesses'      => $grammarIssues ?: ['No major mechanical errors detected.'],
            'suggestions'     => $suggestions,
        ];
    }

    /**
     * Seed a complete 100-mark, 90-minute Group C Written Communication Assessment if none exists.
     */
    public static function ensureDefaultAssessment(PDO $db, ?int $schoolId = null, ?int $createdBy = null): int
    {
        self::ensureTables($db);
        $stmt = $db->prepare("SELECT id FROM wc_assessments WHERE status = 'published' AND (school_id = ? OR school_id IS NULL) ORDER BY school_id DESC, id ASC LIMIT 1");
        $stmt->execute([$schoolId ?: 0]);
        $existingId = (int)$stmt->fetchColumn();
        if ($existingId > 0) {
            return $existingId;
        }

        $cfg = self::getDefaultConfig();
        $db->beginTransaction();
        try {
            $ins = $db->prepare("INSERT INTO wc_assessments (school_id, title, target_group, total_marks, duration_minutes, sections_json, status, created_by) VALUES (?, ?, ?, ?, ?, ?, 'published', ?)");
            $ins->execute([
                $schoolId ?: null,
                $cfg['title'],
                $cfg['target_group'],
                $cfg['total_marks'],
                $cfg['duration_minutes'],
                json_encode($cfg['sections'], JSON_THROW_ON_ERROR),
                $createdBy,
            ]);
            $assessId = (int)$db->lastInsertId();

            $questions = self::defaultQuestionBank();
            $qIns = $db->prepare("INSERT INTO wc_questions (assessment_id, section_key, question_type, question_subtype, prompt_text, passage_text, options_json, correct_answer, max_marks, word_limit_min, word_limit_max, sort_order) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
            foreach ($questions as $idx => $q) {
                $qIns->execute([
                    $assessId,
                    $q['section_key'],
                    $q['question_type'],
                    $q['question_subtype'],
                    $q['prompt_text'],
                    $q['passage_text'] ?? null,
                    isset($q['options']) ? json_encode($q['options']) : null,
                    $q['correct_answer'] ?? null,
                    $q['max_marks'],
                    $q['word_limit_min'] ?? null,
                    $q['word_limit_max'] ?? null,
                    $idx + 1,
                ]);
            }
            $db->commit();
            return $assessId;
        } catch (\Throwable $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Exact 100-mark question set across all 6 sections (15+20+15+20+15+15 = 100).
     */
    public static function defaultQuestionBank(): array
    {
        return [
            // A. Vocabulary (15 marks: 5 x 3)
            ['section_key' => 'vocabulary', 'question_type' => 'mcq', 'question_subtype' => 'synonyms_antonyms', 'prompt_text' => 'Choose the word closest in meaning to "PRAGMATIC":', 'options' => ['A' => 'Idealistic', 'B' => 'Practical', 'C' => 'Careless', 'D' => 'Temporary'], 'correct_answer' => 'B', 'max_marks' => 3],
            ['section_key' => 'vocabulary', 'question_type' => 'mcq', 'question_subtype' => 'synonyms_antonyms', 'prompt_text' => 'Choose the antonym of "EPHEMERAL":', 'options' => ['A' => 'Brief', 'B' => 'Permanent', 'C' => 'Fragile', 'D' => 'Sudden'], 'correct_answer' => 'B', 'max_marks' => 3],
            ['section_key' => 'vocabulary', 'question_type' => 'mcq', 'question_subtype' => 'one_word_substitution', 'prompt_text' => 'One-word substitution for "A person who speaks many languages":', 'options' => ['A' => 'Polyglot', 'B' => 'Pedant', 'C' => 'Recluse', 'D' => 'Novice'], 'correct_answer' => 'A', 'max_marks' => 3],
            ['section_key' => 'vocabulary', 'question_type' => 'mcq', 'question_subtype' => 'word_meaning', 'prompt_text' => 'Select the accurate meaning of "UBIQUITOUS":', 'options' => ['A' => 'Rarely seen', 'B' => 'Present everywhere', 'C' => 'Outdated', 'D' => 'Unclear'], 'correct_answer' => 'B', 'max_marks' => 3],
            ['section_key' => 'vocabulary', 'question_type' => 'mcq', 'question_subtype' => 'correct_usage', 'prompt_text' => 'Choose the sentence with correct word usage:', 'options' => ['A' => 'The policy will effect citizens positively.', 'B' => 'The policy will affect citizens positively.', 'C' => 'The affect of the policy was positive.', 'D' => 'She was adverse to the idea.'], 'correct_answer' => 'B', 'max_marks' => 3],

            // B. Grammar & Sentence Formation (20 marks: 5 x 4)
            ['section_key' => 'grammar', 'question_type' => 'mcq', 'question_subtype' => 'subject_verb_agreement', 'prompt_text' => 'Select the grammatically correct sentence:', 'options' => ['A' => 'Neither of the candidates were selected.', 'B' => 'Neither of the candidates was selected.', 'C' => 'Each of the players have arrived.', 'D' => 'The committee are divided in its vote.'], 'correct_answer' => 'B', 'max_marks' => 4],
            ['section_key' => 'grammar', 'question_type' => 'mcq', 'question_subtype' => 'tenses', 'prompt_text' => 'Fill in the blank: By next June, she _____ her degree.', 'options' => ['A' => 'completes', 'B' => 'completed', 'C' => 'will have completed', 'D' => 'is completing'], 'correct_answer' => 'C', 'max_marks' => 4],
            ['section_key' => 'grammar', 'question_type' => 'mcq', 'question_subtype' => 'prepositions', 'prompt_text' => 'Choose the correct preposition: He is proficient _____ public administration.', 'options' => ['A' => 'at', 'B' => 'in', 'C' => 'with', 'D' => 'for'], 'correct_answer' => 'B', 'max_marks' => 4],
            ['section_key' => 'grammar', 'question_type' => 'mcq', 'question_subtype' => 'error_identification', 'prompt_text' => 'Identify the segment with an error: "Scarcely had he reached the station / than the train / departed on time."', 'options' => ['A' => 'Scarcely had he reached the station', 'B' => 'than the train', 'C' => 'departed on time', 'D' => 'No error'], 'correct_answer' => 'B', 'max_marks' => 4],
            ['section_key' => 'grammar', 'question_type' => 'mcq', 'question_subtype' => 'sentence_correction', 'prompt_text' => 'Choose the best correction: "Despite of the heavy rain, the seminar started on schedule."', 'options' => ['A' => 'Despite the heavy rain, the seminar started on schedule.', 'B' => 'In spite the heavy rain, the seminar started on schedule.', 'C' => 'Despite of heavy rain, the seminar started.', 'D' => 'Although the heavy rain, the seminar started.'], 'correct_answer' => 'A', 'max_marks' => 4],

            // C. Reading Comprehension (15 marks: 3 x 5)
            ['section_key' => 'reading_comprehension', 'question_type' => 'mcq', 'question_subtype' => 'main_idea', 'passage_text' => 'Digital public infrastructure has transformed citizen services by reducing paperwork and enabling instant verification. However, equitable access requires reliable connectivity and digital literacy across rural districts.', 'prompt_text' => 'What is the main idea of the passage?', 'options' => ['A' => 'Paperwork cannot be digitized.', 'B' => 'Digital public infrastructure improves services but needs connectivity and literacy to be equitable.', 'C' => 'Rural districts do not need digital services.', 'D' => 'Instant verification increases paperwork.'], 'correct_answer' => 'B', 'max_marks' => 5],
            ['section_key' => 'reading_comprehension', 'question_type' => 'mcq', 'question_subtype' => 'inference', 'passage_text' => 'Digital public infrastructure has transformed citizen services by reducing paperwork and enabling instant verification. However, equitable access requires reliable connectivity and digital literacy across rural districts.', 'prompt_text' => 'What can be inferred if digital literacy lags in rural areas?', 'options' => ['A' => 'Service benefits will remain unevenly distributed.', 'B' => 'Connectivity will automatically improve.', 'C' => 'Paperwork will disappear everywhere.', 'D' => 'Verification speed will double.'], 'correct_answer' => 'A', 'max_marks' => 5],
            ['section_key' => 'reading_comprehension', 'question_type' => 'mcq', 'question_subtype' => 'contextual_vocabulary', 'passage_text' => 'Digital public infrastructure has transformed citizen services by reducing paperwork and enabling instant verification. However, equitable access requires reliable connectivity and digital literacy across rural districts.', 'prompt_text' => 'In the passage, "equitable" most nearly means:', 'options' => ['A' => 'Expensive', 'B' => 'Fair and inclusive', 'C' => 'Optional', 'D' => 'Temporary'], 'correct_answer' => 'B', 'max_marks' => 5],

            // D. Written Expression (20 marks: descriptive essay/summary)
            ['section_key' => 'written_expression', 'question_type' => 'descriptive', 'question_subtype' => 'essay_writing', 'prompt_text' => 'Write a structured essay on "The Role of Continuous Skill Development in Career Readiness for Graduates and Civil Service Aspirants." Include clear arguments, examples, and a concise conclusion.', 'max_marks' => 20, 'word_limit_min' => 120, 'word_limit_max' => 300],

            // E. Practical Communication (15 marks: formal email/application)
            ['section_key' => 'practical_communication', 'question_type' => 'descriptive', 'question_subtype' => 'formal_email', 'prompt_text' => 'Write a formal email to the District Training Coordinator requesting permission to reschedule your upcoming workshop slot due to a documented university examination clash. Maintain professional tone, subject line, and clear details.', 'max_marks' => 15, 'word_limit_min' => 80, 'word_limit_max' => 220],

            // F. Critical Expression (15 marks: 1 MCQ sentence arrangement 5m + 1 descriptive logical argument 10m)
            ['section_key' => 'critical_expression', 'question_type' => 'mcq', 'question_subtype' => 'sentence_arrangement', 'prompt_text' => 'Arrange to form a coherent paragraph: (P) Therefore, critical reading must accompany memorization. (Q) Competitive exams test analytical judgment under time pressure. (R) Candidates who rely solely on rote facts struggle with inference questions.', 'options' => ['A' => 'P-Q-R', 'B' => 'Q-R-P', 'C' => 'R-P-Q', 'D' => 'Q-P-R'], 'correct_answer' => 'B', 'max_marks' => 5],
            ['section_key' => 'critical_expression', 'question_type' => 'descriptive', 'question_subtype' => 'argument_development', 'prompt_text' => 'Present a logical, balanced argument (with at least two supporting reasons) on whether open-book analytical assessments improve deep learning compared to pure recall tests.', 'max_marks' => 10, 'word_limit_min' => 60, 'word_limit_max' => 180],
        ];
    }

    public static function startOrResumeAttempt(PDO $db, int $assessmentId, int $studentUserId, ?int $schoolId): array
    {
        self::ensureTables($db);
        $stmt = $db->prepare("SELECT * FROM wc_attempts WHERE assessment_id = ? AND student_user_id = ? AND status = 'in_progress' ORDER BY id DESC LIMIT 1");
        $stmt->execute([$assessmentId, $studentUserId]);
        $attempt = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$attempt) {
            $ins = $db->prepare("INSERT INTO wc_attempts (assessment_id, student_user_id, school_id, status, started_at) VALUES (?, ?, ?, 'in_progress', NOW())");
            $ins->execute([$assessmentId, $studentUserId, $schoolId ?: null]);
            $aid = (int)$db->lastInsertId();
            $stmt2 = $db->prepare("SELECT * FROM wc_attempts WHERE id = ?");
            $stmt2->execute([$aid]);
            $attempt = $stmt2->fetch(PDO::FETCH_ASSOC);
        }
        return $attempt;
    }

    public static function autosaveAnswer(PDO $db, int $attemptId, int $questionId, string $sectionKey, ?string $answer, bool $isFlagged): void
    {
        $trimmed = trim((string)$answer);
        $isUnanswered = $trimmed === '' ? 1 : 0;
        $stmt = $db->prepare("
            INSERT INTO wc_answers (attempt_id, question_id, section_key, student_answer, is_flagged, is_unanswered)
            VALUES (?, ?, ?, ?, ?, ?)
            ON DUPLICATE KEY UPDATE
                student_answer = VALUES(student_answer),
                is_flagged     = VALUES(is_flagged),
                is_unanswered  = VALUES(is_unanswered)
        ");
        $stmt->execute([$attemptId, $questionId, $sectionKey, $trimmed, $isFlagged ? 1 : 0, $isUnanswered]);
    }

    public static function submitAttempt(PDO $db, int $attemptId, int $studentUserId, array $submittedAnswers = [], array $flaggedIds = []): array
    {
        $db->beginTransaction();
        try {
            $attStmt = $db->prepare("SELECT * FROM wc_attempts WHERE id = ? AND student_user_id = ? FOR UPDATE");
            $attStmt->execute([$attemptId, $studentUserId]);
            $attempt = $attStmt->fetch(PDO::FETCH_ASSOC);
            if (!$attempt) {
                throw new InvalidArgumentException('Attempt not found or access denied.');
            }
            if ($attempt['status'] !== 'in_progress') {
                $db->commit();
                return $attempt;
            }

            $qStmt = $db->prepare("SELECT * FROM wc_questions WHERE assessment_id = ? ORDER BY sort_order ASC, id ASC");
            $qStmt->execute([(int)$attempt['assessment_id']]);
            $questions = $qStmt->fetchAll(PDO::FETCH_ASSOC);

            $objScore = 0.0;
            $descSuggested = 0.0;
            $hasDescriptive = false;

            $existingAns = [];
            $eaStmt = $db->prepare("SELECT question_id, student_answer, is_flagged FROM wc_answers WHERE attempt_id = ?");
            $eaStmt->execute([$attemptId]);
            foreach ($eaStmt->fetchAll(PDO::FETCH_ASSOC) as $ea) {
                $existingAns[(int)$ea['question_id']] = $ea;
            }

            $upAns = $db->prepare("
                INSERT INTO wc_answers (attempt_id, question_id, section_key, student_answer, is_flagged, is_correct, is_unanswered, objective_marks, suggested_rubric_json, suggested_marks, final_marks)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
                ON DUPLICATE KEY UPDATE
                    student_answer        = VALUES(student_answer),
                    is_flagged            = VALUES(is_flagged),
                    is_correct            = VALUES(is_correct),
                    is_unanswered         = VALUES(is_unanswered),
                    objective_marks       = VALUES(objective_marks),
                    suggested_rubric_json = VALUES(suggested_rubric_json),
                    suggested_marks       = VALUES(suggested_marks),
                    final_marks           = VALUES(final_marks)
            ");

            foreach ($questions as $q) {
                $qid      = (int)$q['id'];
                $maxMarks = (float)$q['max_marks'];
                $rawAns   = array_key_exists($qid, $submittedAnswers)
                    ? (string)$submittedAnswers[$qid]
                    : (string)($existingAns[$qid]['student_answer'] ?? '');
                $ans      = trim($rawAns);
                $isUnans  = $ans === '' ? 1 : 0;
                $flagged  = in_array($qid, $flaggedIds, true) ? 1 : (int)($existingAns[$qid]['is_flagged'] ?? 0);

                if ($q['question_type'] === 'mcq') {
                    $isCorrect = ($isUnans === 0 && strtoupper($ans) === strtoupper(trim((string)$q['correct_answer']))) ? 1 : 0;
                    $awarded   = $isCorrect ? $maxMarks : 0.0;
                    $objScore += $awarded;
                    $upAns->execute([$attemptId, $qid, $q['section_key'], $ans, $flagged, $isCorrect, $isUnans, $awarded, null, null, $awarded]);
                } else {
                    $hasDescriptive = true;
                    $eval = self::evaluateDescriptiveResponse((string)$q['prompt_text'], $ans, $maxMarks, (int)($q['word_limit_min'] ?? 30));
                    $sugMarks = (float)$eval['suggested_marks'];
                    $descSuggested += $sugMarks;
                    // Do not publish unreviewed descriptive marks as final_marks (keep NULL until teacher review)
                    $upAns->execute([$attemptId, $qid, $q['section_key'], $ans, $flagged, null, $isUnans, 0.0, json_encode($eval, JSON_THROW_ON_ERROR), $sugMarks, null]);
                }
            }

            $newStatus = $hasDescriptive ? 'pending_review' : 'evaluated';
            $finalTotal = $hasDescriptive ? null : round($objScore, 2);
            $pct        = $finalTotal !== null ? round(($finalTotal / self::TOTAL_MARKS) * 100, 2) : null;
            $band       = $pct !== null ? self::classifyScore($pct)['band'] : null;

            $uAtt = $db->prepare("
                UPDATE wc_attempts
                SET status = ?, submitted_at = NOW(), objective_score = ?, descriptive_suggested_score = ?,
                    descriptive_final_score = ?, total_score = ?, overall_percentage = ?, performance_band = ?
                WHERE id = ?
            ");
            $uAtt->execute([
                $newStatus,
                round($objScore, 2),
                round($descSuggested, 2),
                $hasDescriptive ? null : 0.00,
                $finalTotal,
                $pct,
                $band,
                $attemptId,
            ]);

            $db->commit();
            $res = $db->prepare("SELECT * FROM wc_attempts WHERE id = ?");
            $res->execute([$attemptId]);
            return $res->fetch(PDO::FETCH_ASSOC) ?: [];
        } catch (\Throwable $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            throw $e;
        }
    }

    public static function approveReview(PDO $db, int $attemptId, int $reviewerId, array $finalMarksByQuestion, array $notesByQuestion, string $teacherFeedback, ?int $restrictSchoolId = null): array
    {
        $db->beginTransaction();
        try {
            $attStmt = $db->prepare("SELECT * FROM wc_attempts WHERE id = ? FOR UPDATE");
            $attStmt->execute([$attemptId]);
            $attempt = $attStmt->fetch(PDO::FETCH_ASSOC);
            if (!$attempt || ($restrictSchoolId !== null && (int)($attempt['school_id'] ?? 0) !== $restrictSchoolId)) {
                throw new InvalidArgumentException('Attempt not found or access denied.');
            }

            $ansStmt = $db->prepare("
                SELECT a.*, q.max_marks, q.question_type
                FROM wc_answers a
                JOIN wc_questions q ON q.id = a.question_id
                WHERE a.attempt_id = ?
            ");
            $ansStmt->execute([$attemptId]);
            $answers = $ansStmt->fetchAll(PDO::FETCH_ASSOC);

            $objTotal  = 0.0;
            $descFinal = 0.0;
            $upAns = $db->prepare("UPDATE wc_answers SET final_marks = ?, evaluator_notes = ? WHERE id = ?");

            foreach ($answers as $a) {
                $qid = (int)$a['question_id'];
                $max = (float)$a['max_marks'];
                if ($a['question_type'] === 'mcq') {
                    $objTotal += (float)$a['objective_marks'];
                } else {
                    $raw = $finalMarksByQuestion[$qid] ?? $a['final_marks'] ?? $a['suggested_marks'] ?? 0;
                    $val = max(0.0, min($max, round((float)$raw, 2)));
                    $descFinal += $val;
                    $note = trim((string)($notesByQuestion[$qid] ?? $a['evaluator_notes'] ?? ''));
                    $upAns->execute([$val, $note, (int)$a['id']]);
                }
            }

            $total = round($objTotal + $descFinal, 2);
            $pct   = round(($total / self::TOTAL_MARKS) * 100, 2);
            $band  = self::classifyScore($pct)['band'];

            $uAtt = $db->prepare("
                UPDATE wc_attempts
                SET status = 'evaluated', descriptive_final_score = ?, total_score = ?,
                    overall_percentage = ?, performance_band = ?, teacher_feedback = ?,
                    reviewed_by = ?, reviewed_at = NOW()
                WHERE id = ?
            ");
            $uAtt->execute([round($descFinal, 2), $total, $pct, $band, trim($teacherFeedback), $reviewerId, $attemptId]);
            $db->commit();

            $res = $db->prepare("SELECT * FROM wc_attempts WHERE id = ?");
            $res->execute([$attemptId]);
            return $res->fetch(PDO::FETCH_ASSOC) ?: [];
        } catch (\Throwable $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            throw $e;
        }
    }

    public static function buildReport(PDO $db, int $attemptId, ?int $restrictStudentId = null, ?int $restrictSchoolId = null): ?array
    {
        self::ensureTables($db);
        $sql = "
            SELECT att.*, a.title AS assessment_title, a.target_group, a.total_marks AS assessment_max_marks,
                   COALESCE(NULLIF(st.full_name, ''), u.email) AS student_name, u.email AS student_email
            FROM wc_attempts att
            JOIN wc_assessments a ON a.id = att.assessment_id
            JOIN users u ON u.id = att.student_user_id
            LEFT JOIN students st ON st.user_id = u.id
            WHERE att.id = ?
        ";
        $params = [$attemptId];
        if ($restrictStudentId !== null) {
            $sql .= " AND att.student_user_id = ?";
            $params[] = $restrictStudentId;
        }
        if ($restrictSchoolId !== null) {
            $sql .= " AND att.school_id = ?";
            $params[] = $restrictSchoolId;
        }
        $stmt = $db->prepare($sql . " LIMIT 1");
        $stmt->execute($params);
        $attempt = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$attempt) {
            return null;
        }

        $cfg = self::getDefaultConfig();
        $qStmt = $db->prepare("
            SELECT q.*, ans.student_answer, ans.is_flagged, ans.is_correct, ans.is_unanswered,
                   ans.objective_marks, ans.suggested_rubric_json, ans.suggested_marks, ans.final_marks, ans.evaluator_notes
            FROM wc_questions q
            LEFT JOIN wc_answers ans ON ans.question_id = q.id AND ans.attempt_id = ?
            WHERE q.assessment_id = ?
            ORDER BY q.sort_order ASC, q.id ASC
        ");
        $qStmt->execute([$attemptId, (int)$attempt['assessment_id']]);
        $rows = $qStmt->fetchAll(PDO::FETCH_ASSOC);

        $secData = [];
        foreach ($cfg['sections'] as $sk => $meta) {
            $secData[$sk] = [
                'key'             => $sk,
                'label'           => $meta['label'],
                'max_marks'       => (float)$meta['max_marks'],
                'obtained'        => 0.0,
                'suggested_only'  => 0.0,
                'recommendations' => $meta['recommendations'],
                'keywords'        => $meta['keywords'],
            ];
        }

        $descriptiveDetails = [];
        $weaknesses = [];
        foreach ($rows as $r) {
            $sk = $r['section_key'];
            if (!isset($secData[$sk])) {
                continue;
            }
            if ($r['question_type'] === 'mcq') {
                $secData[$sk]['obtained'] += (float)($r['objective_marks'] ?? 0);
            } else {
                $awarded = $r['final_marks'] !== null ? (float)$r['final_marks'] : (float)($r['suggested_marks'] ?? 0);
                if ($r['final_marks'] !== null) {
                    $secData[$sk]['obtained'] += $awarded;
                } else {
                    $secData[$sk]['suggested_only'] += $awarded;
                }
                $rubricEval = !empty($r['suggested_rubric_json']) ? json_decode((string)$r['suggested_rubric_json'], true) : null;
                if (!empty($rubricEval['weaknesses'])) {
                    foreach ($rubricEval['weaknesses'] as $w) {
                        if ($w !== 'No major mechanical errors detected.') {
                            $weaknesses[] = $w;
                        }
                    }
                }
                $descriptiveDetails[] = [
                    'question_id'     => (int)$r['id'],
                    'section_label'   => $secData[$sk]['label'],
                    'prompt'          => (string)$r['prompt_text'],
                    'student_answer'  => (string)($r['student_answer'] ?? ''),
                    'max_marks'       => (float)$r['max_marks'],
                    'suggested_marks' => $r['suggested_marks'] !== null ? (float)$r['suggested_marks'] : null,
                    'final_marks'     => $r['final_marks'] !== null ? (float)$r['final_marks'] : null,
                    'rubric'          => $rubricEval,
                    'evaluator_notes' => (string)($r['evaluator_notes'] ?? ''),
                ];
            }
        }

        $sectionsOut = [];
        foreach ($secData as $sk => $sd) {
            $effectiveScore = $attempt['status'] === 'evaluated' ? $sd['obtained'] : ($sd['obtained'] + $sd['suggested_only']);
            $pct = $sd['max_marks'] > 0 ? round(($effectiveScore / $sd['max_marks']) * 100, 1) : 0.0;
            $band = self::classifyScore($pct);
            $sectionsOut[] = array_merge($sd, [
                'score'      => round($effectiveScore, 2),
                'percentage' => $pct,
                'band'       => $band['band'],
                'hex'        => $band['hex'],
                'bg_hex'     => $band['bg_hex'],
                'text_hex'   => $band['text_hex'],
                'difficulty' => $band['difficulty'],
            ]);
        }

        $sortedDesc = $sectionsOut;
        usort($sortedDesc, static fn(array $a, array $b): int => $b['percentage'] <=> $a['percentage']);
        $strongest = $sortedDesc[0];
        $weakest   = $sortedDesc[count($sortedDesc) - 1];

        $overallScore = $attempt['total_score'] !== null
            ? (float)$attempt['total_score']
            : round((float)$attempt['objective_score'] + (float)$attempt['descriptive_suggested_score'], 2);
        $overallPct = round(($overallScore / self::TOTAL_MARKS) * 100, 2);
        $overallBand = self::classifyScore($overallPct);

        // Dynamic improvement plan: prioritize sections below 66%
        $improvementPlan = array_values(array_filter($sectionsOut, static fn(array $s): bool => $s['percentage'] < 66));
        usort($improvementPlan, static fn(array $a, array $b): int => $a['percentage'] <=> $b['percentage']);
        if (empty($improvementPlan)) {
            $improvementPlan = [$weakest];
        }

        $historyStmt = $db->prepare("SELECT id, status, total_score, overall_percentage, performance_band, submitted_at, created_at FROM wc_attempts WHERE student_user_id = ? AND status != 'in_progress' ORDER BY id DESC LIMIT 10");
        $historyStmt->execute([(int)$attempt['student_user_id']]);
        $history = $historyStmt->fetchAll(PDO::FETCH_ASSOC);

        return [
            'attempt'             => $attempt,
            'sections'            => $sectionsOut,
            'overall_score'       => $overallScore,
            'overall_percentage'  => $overallPct,
            'overall_band'        => $overallBand,
            'strongest_section'   => $strongest,
            'weakest_section'     => $weakest,
            'descriptive_details' => $descriptiveDetails,
            'weaknesses'          => array_values(array_unique($weaknesses)),
            'improvement_plan'    => $improvementPlan,
            'next_recommendation' => self::recommendNextActivity($db, $weakest, (int)$attempt['student_user_id']),
            'history'             => $history,
        ];
    }

    public static function recommendNextActivity(PDO $db, array $weakestSection, int $studentUserId): array
    {
        $rec = [
            'section_label'   => $weakestSection['label'],
            'percentage'      => $weakestSection['percentage'],
            'band'            => $weakestSection['band'],
            'difficulty'      => ucfirst($weakestSection['difficulty'] ?? 'easy'),
            'quiz_available'  => false,
            'quiz_title'      => null,
            'start_url'       => null,
            'tracking_status' => 'not_started',
            'message'         => "No published QuizWiz practice quiz currently matches {$weakestSection['label']}. Use the dynamic improvement plan below to practice.",
        ];
        try {
            $rows = $db->query("
                SELECT aa.id, aa.title, aa.folder_name, COALESCE(s.name, '') AS subject_name
                FROM academic_assessments aa
                LEFT JOIN subjects s ON s.id = aa.subject_id
                WHERE aa.status = 'published'
                ORDER BY aa.id DESC
                LIMIT 100
            ")->fetchAll(PDO::FETCH_ASSOC);
            $matched = null;
            foreach ($rows as $r) {
                $hay = strtolower(($r['title'] ?? '') . ' ' . ($r['folder_name'] ?? '') . ' ' . ($r['subject_name'] ?? ''));
                foreach ($weakestSection['keywords'] ?? [] as $kw) {
                    if ($kw !== '' && str_contains($hay, strtolower($kw))) {
                        $matched = $r;
                        break 2;
                    }
                }
            }
            if ($matched) {
                $qid = (int)$matched['id'];
                $rec['quiz_available'] = true;
                $rec['quiz_title']     = (string)$matched['title'];
                $rec['start_url']      = '/student/take-assessment?id=' . $qid;
                $rec['message']        = "Recommended to strengthen {$weakestSection['label']} ({$weakestSection['percentage']}% · {$weakestSection['band']}).";
                $sub = $db->prepare("SELECT status FROM assessment_submissions WHERE assessment_id = ? AND student_user_id = ? ORDER BY id DESC LIMIT 1");
                $sub->execute([$qid, $studentUserId]);
                $st = $sub->fetchColumn();
                if ($st === 'in_progress') {
                    $rec['tracking_status'] = 'in_progress';
                } elseif (in_array($st, ['submitted', 'evaluated', 'late'], true)) {
                    $rec['tracking_status'] = 'completed';
                }
            }
        } catch (\Throwable $e) {
            error_log('WrittenCommunication::recommendNextActivity error: ' . $e->getMessage());
        }
        return $rec;
    }

    public static function getLatestForStudent(PDO $db, int $studentUserId): ?array
    {
        self::ensureTables($db);
        $stmt = $db->prepare("SELECT * FROM wc_attempts WHERE student_user_id = ? ORDER BY id DESC LIMIT 1");
        $stmt->execute([$studentUserId]);
        return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    }
}
