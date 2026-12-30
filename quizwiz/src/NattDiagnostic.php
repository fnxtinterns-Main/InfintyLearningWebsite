<?php
declare(strict_types=1);

namespace App;

use InvalidArgumentException;
use PDO;

/**
 * National Aptitude & Talent Test (NATT) — Diagnostic Assessment,
 * Performance Band Classification, Improvement Plan & Quiz Recommendation Engine.
 */
final class NattDiagnostic
{
    public const DEFAULT_VERSION = 'natt_group_c_v1';

    public const BENCHMARK_DISCLAIMER = 'Benchmark Reference: The original NATT report references a comparison population of professionally qualified working and studying Indians aged 22–30 years. These performance bands and benchmark references should be interpreted in the context of the original assessment methodology. They do not necessarily represent a direct comparison with every Group C student. This report uses the assessment results to identify individual strengths and areas for targeted improvement.';

    /**
     * Centralized, configurable NATT assessment definitions.
     * Note: "Communication" is intentionally excluded from this NATT configuration.
     */
    public static function getConfig(string $version = self::DEFAULT_VERSION): array
    {
        $configs = [
            'natt_group_c_v1' => [
                'version'             => 'natt_group_c_v1',
                'assessment_name'     => 'National Aptitude & Talent Test (NATT)',
                'student_category'    => 'Group C',
                'max_marks_per_skill' => 100,
                'total_max_marks'     => 500,
                'skills'              => [
                    'verbal_ability' => [
                        'key'                => 'verbal_ability',
                        'label'              => 'Verbal Ability',
                        'short_label'        => 'Verbal Ability',
                        'focus'              => 'Vocabulary and language proficiency.',
                        'target_score'       => 66,
                        'target_label'       => '66+ (High)',
                        'target_band'        => 'High',
                        'practice_frequency' => '30 mins daily (5–6 days/week)',
                        'measurement'        => 'Bi-weekly 25-question vocabulary & grammar accuracy check',
                        'keywords'           => ['verbal', 'english', 'grammar', 'vocabulary', 'language'],
                        'activities'         => [
                            'Daily reading practice.',
                            'Vocabulary-building exercises.',
                            'Synonyms and antonyms.',
                            'Grammar and sentence correction.',
                            'Passage-based quizzes.',
                        ],
                    ],
                    'quantitative_aptitude' => [
                        'key'                => 'quantitative_aptitude',
                        'label'              => 'Quantitative Aptitude',
                        'short_label'        => 'Quant. Aptitude',
                        'focus'              => 'Maintaining excellent performance.',
                        'target_score'       => 86,
                        'target_label'       => 'Maintain 86+ (Very High)',
                        'target_band'        => 'Very High',
                        'practice_frequency' => '2–3 timed sessions/week',
                        'measurement'        => 'Weekly speed & accuracy benchmark under timed exam conditions',
                        'keywords'           => ['quantitative', 'quant', 'math', 'mathematics', 'arithmetic', 'aptitude'],
                        'activities'         => [
                            'Advanced quantitative mock tests.',
                            'Timed problem-solving.',
                            'Advanced mathematical aptitude questions.',
                            'Weekly performance monitoring.',
                        ],
                    ],
                    'reasoning' => [
                        'key'                => 'reasoning',
                        'label'              => 'Reasoning',
                        'short_label'        => 'Reasoning',
                        'focus'              => 'Advanced reasoning ability.',
                        'target_score'       => 86,
                        'target_label'       => '86+ (Very High)',
                        'target_band'        => 'Very High',
                        'practice_frequency' => '3–4 sessions/week',
                        'measurement'        => 'Weekly timed puzzle & logical reasoning set score tracking',
                        'keywords'           => ['reasoning', 'logic', 'logical', 'puzzle', 'analytical'],
                        'activities'         => [
                            'Weekly puzzle practice.',
                            'Number and letter series.',
                            'Logical reasoning exercises.',
                            'Pattern recognition.',
                            'Advanced reasoning mock tests.',
                        ],
                    ],
                    'reading_comprehension' => [
                        'key'                => 'reading_comprehension',
                        'label'              => 'Reading Comprehension',
                        'short_label'        => 'Reading Comp.',
                        'focus'              => 'Reading speed and comprehension accuracy.',
                        'target_score'       => 66,
                        'target_label'       => '66+ (High)',
                        'target_band'        => 'High',
                        'practice_frequency' => '20–30 mins daily + 1 weekly timed test',
                        'measurement'        => 'Weekly passage accuracy & words-per-minute comprehension check',
                        'keywords'           => ['reading', 'comprehension', 'passage', 'rc', 'verbal'],
                        'activities'         => [
                            'Daily passage reading.',
                            'Timed comprehension exercises.',
                            'Main-idea identification.',
                            'Inference-based questions.',
                            'Weekly reading comprehension tests.',
                        ],
                    ],
                    'gk_gs_current_affairs' => [
                        'key'                => 'gk_gs_current_affairs',
                        'label'              => 'GK - GS - Current Affairs',
                        'short_label'        => 'GK - GS - CA',
                        'focus'              => 'General awareness and knowledge development.',
                        'target_score'       => 50,
                        'target_label'       => '50+ (Moderate)',
                        'target_band'        => 'Moderate',
                        'practice_frequency' => '30–45 mins daily + weekly revision test',
                        'measurement'        => 'Weekly 50-question GK/GS/Current Affairs retention quiz',
                        'keywords'           => ['gk', 'general knowledge', 'general studies', 'current affairs', 'polity', 'history', 'geography', 'quizwiz'],
                        'activities'         => [
                            'Daily current affairs quizzes.',
                            'Monthly current affairs compilations.',
                            'Static GK modules.',
                            'Indian Polity, History and Geography practice.',
                            'Weekly revision tests.',
                        ],
                    ],
                ],
            ],
        ];

        if (!isset($configs[$version])) {
            throw new InvalidArgumentException("Unknown NATT assessment version: {$version}");
        }
        return $configs[$version];
    }

    /**
     * Centralized performance band classifier (single source of truth).
     * 0–49: Below Average (Red), 50–65: Moderate (Yellow),
     * 66–85: High (Green), 86–100: Very High (Blue).
     */
    public static function classifyBand(int|float $score): array
    {
        if (!is_finite((float)$score) || $score < 0 || $score > 100) {
            throw new InvalidArgumentException("Skill score must be between 0 and 100, got: {$score}");
        }

        if ($score <= 49) {
            return [
                'band'       => 'Below Average',
                'color_name' => 'Red',
                'hex'        => '#DC2626',
                'bg_hex'     => '#FEE2E2',
                'text_hex'   => '#991B1B',
                'difficulty' => 'easy',
                'is_strength'=> false,
            ];
        }
        if ($score <= 65) {
            return [
                'band'       => 'Moderate',
                'color_name' => 'Yellow',
                'hex'        => '#EAB308',
                'bg_hex'     => '#FEF9C3',
                'text_hex'   => '#854D0E',
                'difficulty' => 'medium',
                'is_strength'=> false,
            ];
        }
        if ($score <= 85) {
            return [
                'band'       => 'High',
                'color_name' => 'Green',
                'hex'        => '#16A34A',
                'bg_hex'     => '#DCFCE7',
                'text_hex'   => '#166534',
                'difficulty' => 'hard',
                'is_strength'=> true,
            ];
        }

        return [
            'band'       => 'Very High',
            'color_name' => 'Blue',
            'hex'        => '#2563EB',
            'bg_hex'     => '#DBEAFE',
            'text_hex'   => '#1E40AF',
            'difficulty' => 'hard',
            'is_strength'=> true,
        ];
    }

    /**
     * Validate raw skill scores strictly (no silent zeroing for missing/invalid values).
     */
    public static function validateScores(array $rawScores, string $version = self::DEFAULT_VERSION): array
    {
        $cfg = self::getConfig($version);
        $clean = [];
        foreach ($cfg['skills'] as $key => $meta) {
            if (!array_key_exists($key, $rawScores) || $rawScores[$key] === null || $rawScores[$key] === '') {
                throw new InvalidArgumentException("Missing score for required NATT skill: {$meta['label']}");
            }
            $val = $rawScores[$key];
            if (!is_int($val) && !is_float($val) && !(is_string($val) && is_numeric(trim($val)))) {
                throw new InvalidArgumentException("Score for {$meta['label']} must be numeric.");
            }
            $num = round((float)$val, 2);
            if ($num < 0 || $num > $cfg['max_marks_per_skill']) {
                throw new InvalidArgumentException("Score for {$meta['label']} must be between 0 and {$cfg['max_marks_per_skill']}.");
            }
            $clean[$key] = (floor($num) == $num) ? (int)$num : $num;
        }
        return $clean;
    }

    /**
     * Generate complete diagnostic analysis & personalized improvement plan.
     */
    public static function analyze(array $rawScores, array $studentMeta = [], ?PDO $db = null, int $studentUserId = 0, string $version = self::DEFAULT_VERSION): array
    {
        $cfg    = self::getConfig($version);
        $scores = self::validateScores($rawScores, $version);

        $bandCounts = [
            'Very High'     => 0,
            'High'          => 0,
            'Moderate'      => 0,
            'Below Average' => 0,
        ];

        $skillRows        = [];
        $strengths        = [];
        $improvementAreas = [];
        $plans            = [];
        $totalObtained    = 0;

        foreach ($cfg['skills'] as $key => $meta) {
            $score = $scores[$key];
            $totalObtained += $score;
            $bandInfo = self::classifyBand($score);
            $bandCounts[$bandInfo['band']]++;

            $row = [
                'key'         => $key,
                'label'       => $meta['label'],
                'short_label' => $meta['short_label'],
                'score'       => $score,
                'max_marks'   => $cfg['max_marks_per_skill'],
                'band'        => $bandInfo['band'],
                'color_name'  => $bandInfo['color_name'],
                'hex'         => $bandInfo['hex'],
                'bg_hex'      => $bandInfo['bg_hex'],
                'text_hex'    => $bandInfo['text_hex'],
                'difficulty'  => $bandInfo['difficulty'],
                'is_strength' => $bandInfo['is_strength'],
                'keywords'    => $meta['keywords'],
            ];
            $skillRows[$key] = $row;

            if ($bandInfo['is_strength']) {
                $strengths[] = $row;
            } else {
                $improvementAreas[] = $row;
            }

            $plans[] = [
                'key'                => $key,
                'skill'              => $meta['label'],
                'current_score'      => $score,
                'current_band'       => $bandInfo['band'],
                'band_hex'           => $bandInfo['hex'],
                'band_bg'            => $bandInfo['bg_hex'],
                'band_text'          => $bandInfo['text_hex'],
                'focus'              => $meta['focus'],
                'target_score'       => $meta['target_score'],
                'target_label'       => $meta['target_label'],
                'target_band'        => $meta['target_band'],
                'activities'         => $meta['activities'],
                'practice_frequency' => $meta['practice_frequency'],
                'measurement'        => $meta['measurement'],
            ];
        }

        usort($strengths, static fn(array $a, array $b): int => $b['score'] <=> $a['score']);
        usort($improvementAreas, static fn(array $a, array $b): int => $a['score'] <=> $b['score']);

        $allSortedDesc = array_values($skillRows);
        usort($allSortedDesc, static fn(array $a, array $b): int => $b['score'] <=> $a['score']);
        $strongest = $allSortedDesc[0];
        $weakest   = $allSortedDesc[count($allSortedDesc) - 1];

        $overallPct = round(($totalObtained / $cfg['total_max_marks']) * 100, 2);
        if (floor($overallPct) == $overallPct) {
            $overallPct = (int)$overallPct;
        }

        $summaryText = sprintf(
            'Scored %s/%d (%s%%) across 5 NATT skills. Strongest area: %s (%s, %s). Primary focus area: %s (%s, %s).',
            (string)$totalObtained,
            $cfg['total_max_marks'],
            (string)$overallPct,
            $strongest['label'],
            (string)$strongest['score'],
            $strongest['band'],
            $weakest['label'],
            (string)$weakest['score'],
            $weakest['band']
        );

        $analysis = [
            'assessment_name'     => $cfg['assessment_name'],
            'assessment_version'  => $cfg['version'],
            'student_category'    => $studentMeta['student_group'] ?? $cfg['student_category'],
            'student_name'        => $studentMeta['student_name'] ?? 'Student',
            'assessed_at'         => $studentMeta['assessed_at'] ?? date('Y-m-d'),
            'max_marks_per_skill' => $cfg['max_marks_per_skill'],
            'total_obtained'      => $totalObtained,
            'total_max'           => $cfg['total_max_marks'],
            'overall_percentage'  => $overallPct,
            'band_counts'         => $bandCounts,
            'skills'              => array_values($skillRows),
            'strengths'           => $strengths,
            'improvement_areas'   => $improvementAreas,
            'strongest_skill'     => $strongest,
            'weakest_skill'       => $weakest,
            'overall_summary'     => $summaryText,
            'improvement_plan'    => $plans,
            'disclaimer'          => self::BENCHMARK_DISCLAIMER,
        ];

        $analysis['next_recommendation'] = self::recommendNextQuiz($analysis, $db, $studentUserId);
        return $analysis;
    }

    /**
     * Recommend the next QuizWiz assessment/module for the weakest skill.
     */
    public static function recommendNextQuiz(array $analysis, ?PDO $db = null, int $studentUserId = 0): array
    {
        $weakest = $analysis['weakest_skill'];
        $rec = [
            'skill_key'        => $weakest['key'],
            'skill_label'      => $weakest['label'],
            'current_score'    => $weakest['score'],
            'current_band'     => $weakest['band'],
            'difficulty'       => ucfirst($weakest['difficulty']),
            'quiz_available'   => false,
            'quiz_id'          => null,
            'quiz_title'       => null,
            'start_url'        => null,
            'tracking_status'  => 'not_started',
            'message'          => "No published QuizWiz quiz is currently available for {$weakest['label']}. Check back soon or practice using the recommended study plan below.",
        ];

        if (!$db) {
            return $rec;
        }

        try {
            $keywords = $weakest['keywords'] ?? [];
            $rows = $db->query("
                SELECT aa.id, aa.title, aa.folder_name, aa.duration_minutes, aa.total_marks,
                       COALESCE(s.name, '') AS subject_name
                FROM academic_assessments aa
                LEFT JOIN subjects s ON s.id = aa.subject_id
                WHERE aa.status = 'published'
                ORDER BY aa.id DESC
                LIMIT 100
            ")->fetchAll(PDO::FETCH_ASSOC);

            $matched = null;
            foreach ($rows as $r) {
                $haystack = strtolower(($r['title'] ?? '') . ' ' . ($r['folder_name'] ?? '') . ' ' . ($r['subject_name'] ?? ''));
                foreach ($keywords as $kw) {
                    if ($kw !== '' && str_contains($haystack, strtolower($kw))) {
                        $matched = $r;
                        break 2;
                    }
                }
            }

            if ($matched) {
                $qid = (int)$matched['id'];
                $rec['quiz_available'] = true;
                $rec['quiz_id']        = $qid;
                $rec['quiz_title']     = (string)$matched['title'];
                $rec['start_url']      = '/student/take-assessment?id=' . $qid;
                $rec['message']        = "Recommended to strengthen {$weakest['label']} ({$weakest['score']}/100 · {$weakest['band']}).";

                if ($studentUserId > 0) {
                    $sub = $db->prepare("SELECT status FROM assessment_submissions WHERE assessment_id = ? AND student_user_id = ? ORDER BY id DESC LIMIT 1");
                    $sub->execute([$qid, $studentUserId]);
                    $st = $sub->fetchColumn();
                    if ($st === 'in_progress') {
                        $rec['tracking_status'] = 'in_progress';
                    } elseif (in_array($st, ['submitted', 'evaluated', 'late'], true)) {
                        $rec['tracking_status'] = 'completed';
                    }
                }
            }
        } catch (\Throwable $e) {
            error_log('NattDiagnostic::recommendNextQuiz error: ' . $e->getMessage());
        }

        return $rec;
    }

    public static function ensureTable(?PDO $db = null): void
    {
        $pdo = $db ?? Database::connect();
        $pdo->exec("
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
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");
    }

    public static function saveAssessment(PDO $db, int $studentUserId, ?int $schoolId, array $rawScores, string $assessedAt, ?int $createdBy = null, string $studentGroup = 'Group C', string $version = self::DEFAULT_VERSION): int
    {
        self::ensureTable($db);
        $analysis = self::analyze($rawScores, ['student_group' => $studentGroup, 'assessed_at' => $assessedAt], null, 0, $version);
        $scores = self::validateScores($rawScores, $version);

        $stmt = $db->prepare("
            INSERT INTO natt_assessments
                (student_user_id, school_id, assessment_version, student_group, assessed_at, scores_json, total_obtained, overall_percentage, created_by)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)
        ");
        $stmt->execute([
            $studentUserId,
            $schoolId ?: null,
            $version,
            $studentGroup,
            $assessedAt,
            json_encode($scores, JSON_THROW_ON_ERROR),
            $analysis['total_obtained'],
            $analysis['overall_percentage'],
            $createdBy,
        ]);
        return (int)$db->lastInsertId();
    }

    public static function getLatestForStudent(PDO $db, int $studentUserId): ?array
    {
        self::ensureTable($db);
        $stmt = $db->prepare("SELECT * FROM natt_assessments WHERE student_user_id = ? ORDER BY assessed_at DESC, id DESC LIMIT 1");
        $stmt->execute([$studentUserId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }
}
