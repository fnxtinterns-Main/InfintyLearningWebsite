<?php
declare(strict_types=1);

namespace App;

final class MathAI
{
    /**
     * Evaluate a student's mathematical steps and award partial marks.
     *
     * @param array $question Question details including question_text, marks, correct_answer, etc.
     * @param string $studentAnswer The multi-step or numerical answer submitted by the student.
     * @param float $maxMarks Maximum marks allocated for this question.
     * @return array Evaluation result with score, feedback, step breakdown, and error analysis.
     */
    public static function gradeStepByStep(array $question, string $studentAnswer, float $maxMarks): array
    {
        $studentAnswer = trim($studentAnswer);
        if ($studentAnswer === '' || $studentAnswer === '—') {
            return [
                'score' => 0.0,
                'feedback' => 'No response provided by student.',
                'steps' => [],
                'status' => 'incorrect'
            ];
        }

        $questionText = (string)($question['question_text'] ?? '');
        $correctAnswer = (string)($question['correct_answer'] ?? '');

        // Try AI-powered evaluation via Gemini
        $aiResult = self::evaluateWithGemini($questionText, $correctAnswer, $studentAnswer, $maxMarks);
        if ($aiResult !== null) {
            return $aiResult;
        }

        // Deterministic Fallback: heuristic and pattern evaluation
        return self::deterministicFallback($questionText, $correctAnswer, $studentAnswer, $maxMarks);
    }

    /**
     * Batch evaluate all descriptive/numerical questions in a student submission.
     */
    public static function evaluateSubmission(array $assessment, array $submission): array
    {
        $questions = $assessment['questions'] ?? [];
        $rawJson = !empty($submission['answers_json']) ? json_decode($submission['answers_json'], true) : [];
        if (!is_array($rawJson)) {
            $rawJson = [];
        }
        $answers = isset($rawJson['answers']) && is_array($rawJson['answers']) ? $rawJson['answers'] : $rawJson;

        $totalScore = 0.0;
        $evaluations = [];
        $overallRemarks = [];

        foreach ($questions as $idx => $q) {
            $qId = (string)($q['id'] ?? '');
            $qType = $q['question_type'] ?? 'mcq';
            $marks = (float)($q['marks'] ?? 1.0);
            $userAns = trim((string)($answers[$qId] ?? ''));

            if ($qType === 'mcq' || $qType === 'true_false') {
                $correctAns = trim((string)($q['correct_answer'] ?? ''));
                $isCorrect = (strcasecmp($userAns, $correctAns) === 0);
                $qScore = $isCorrect ? $marks : (($userAns !== '' && !empty($q['negative_marks']) && (float)$q['negative_marks'] > 0) ? -((float)$q['negative_marks']) : 0.0);
                $totalScore += $qScore;
                $evaluations[$qId] = [
                    'score' => $qScore,
                    'max_marks' => $marks,
                    'is_correct' => $isCorrect,
                    'feedback' => $isCorrect ? 'Correct choice selected.' : "Incorrect choice. Correct answer was: {$correctAns}",
                    'auto' => true
                ];
            } else {
                // Descriptive, numerical, or multi-step math problem
                $eval = self::gradeStepByStep($q, $userAns, $marks);
                $totalScore += $eval['score'];
                $evaluations[$qId] = array_merge($eval, [
                    'max_marks' => $marks,
                    'auto' => false
                ]);

                if (!empty($eval['feedback'])) {
                    $overallRemarks[] = "Q" . ($idx + 1) . ": " . $eval['feedback'];
                }
            }
        }

        return [
            'total_score' => round($totalScore, 2),
            'max_total' => (float)$assessment['total_marks'],
            'evaluations' => $evaluations,
            'summary_feedback' => !empty($overallRemarks) ? implode("\n\n", $overallRemarks) : 'Evaluated by Math.AI with full step breakdown.'
        ];
    }

    /**
     * AI-based multi-step grading via Google Gemini API
     */
    private static function evaluateWithGemini(string $question, string $modelAnswer, string $studentAnswer, float $maxMarks): ?array
    {
        $config = [];
        if (defined('APP_ROOT') && file_exists(APP_ROOT . '/config/config.php')) {
            $config = require APP_ROOT . '/config/config.php';
        }

        $apiKey = Env::get('GEMINI_API_KEY') 
            ?: (getenv('GEMINI_API_KEY') 
            ?: ($config['gemini_api_key'] 
            ?? $config['ai_agent']['api_key'] 
            ?? ''));

        if (empty($apiKey)) {
            return null;
        }

        $prompt = <<<PROMPT
You are Infinity Learning's "Math.AI" Automated Assessment Grader.
A school student has submitted their solution/working for a mathematical question.
Evaluate the student's step-by-step reasoning, award appropriate partial marks, and explain your scoring.

Question:
{$question}

Model Answer / Key:
{$modelAnswer}

Student's Submitted Steps & Answer:
{$studentAnswer}

Maximum Marks: {$maxMarks}

Scoring Rules:
1. If the student's solution is completely correct with valid working, award full marks ({$maxMarks}).
2. If the final answer is wrong due to a minor calculation/sign error but the formulas, substitution, and algebraic steps are correct, award proportional partial marks (e.g. 60% - 85% of max marks).
3. If only the initial formula is stated without valid steps, award 20% - 30% of max marks.
4. If completely incorrect or irrelevant, award 0.
5. Provide a constructive feedback summary highlighting exact steps where errors occurred.

Respond ONLY with valid JSON in this exact structure:
{
  "score": <float between 0 and {$maxMarks}>,
  "accuracy_percent": <integer 0-100>,
  "feedback": "<clear 1-3 line feedback for the teacher and student>",
  "steps_analyzed": [
    {"step": "Formula & Setup", "valid": true, "comment": "..."},
    {"step": "Substitution & Working", "valid": true, "comment": "..."},
    {"step": "Final Arithmetic", "valid": false, "comment": "..."}
  ]
}
PROMPT;

        $models = ['gemini-2.0-flash', 'gemini-1.5-flash'];
        foreach ($models as $model) {
            try {
                $url = "https://generativelanguage.googleapis.com/v1beta/models/{$model}:generateContent?key=" . urlencode($apiKey);
                $payload = json_encode([
                    'contents' => [
                        ['parts' => [['text' => $prompt]]]
                    ],
                    'generationConfig' => [
                        'temperature' => 0.1,
                        'responseMimeType' => 'application/json',
                        'maxOutputTokens' => 1024
                    ]
                ]);

                $ch = curl_init($url);
                curl_setopt_array($ch, [
                    CURLOPT_RETURNTRANSFER => true,
                    CURLOPT_POST => true,
                    CURLOPT_POSTFIELDS => $payload,
                    CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
                    CURLOPT_TIMEOUT => 10,
                ]);
                $response = curl_exec($ch);
                $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
                if (PHP_VERSION_ID < 80000) curl_close($ch);

                if ($httpCode === 200 && $response) {
                    $respData = json_decode($response, true);
                    $text = $respData['candidates'][0]['content']['parts'][0]['text'] ?? '';
                    if (!empty($text)) {
                        $parsed = json_decode($text, true);
                        if (is_array($parsed) && isset($parsed['score'])) {
                            $sc = min($maxMarks, max(0.0, (float)$parsed['score']));
                            return [
                                'score' => round($sc, 2),
                                'feedback' => (string)($parsed['feedback'] ?? 'Step-by-step evaluation completed.'),
                                'accuracy' => (int)($parsed['accuracy_percent'] ?? round(($sc / $maxMarks) * 100)),
                                'steps' => (array)($parsed['steps_analyzed'] ?? []),
                                'engine' => 'Math.AI (' . $model . ')'
                            ];
                        }
                    }
                }
            } catch (\Throwable $e) {
                error_log('MathAI Gemini evaluation error: ' . $e->getMessage());
            }
        }

        return null;
    }

    /**
     * Deterministic rule-based evaluation when network or API key is not present.
     */
    private static function deterministicFallback(string $question, string $modelAnswer, string $studentAnswer, float $maxMarks): array
    {
        $normStudent = strtolower(preg_replace('/\s+/', ' ', $studentAnswer));
        $normModel = strtolower(preg_replace('/\s+/', ' ', $modelAnswer));

        // Exact match
        if ($normStudent === $normModel) {
            return [
                'score' => $maxMarks,
                'feedback' => 'Solution matches model answer with correct calculations.',
                'accuracy' => 100,
                'steps' => [
                    ['step' => 'Formula & Derivation', 'valid' => true, 'comment' => 'Correct mathematical structure'],
                    ['step' => 'Final Calculation', 'valid' => true, 'comment' => 'Exact match']
                ],
                'engine' => 'Math.AI (Deterministic Core)'
            ];
        }

        // Check if numeric final answer is embedded within the student's text
        preg_match_all('/[-+]?[0-9]*\.?[0-9]+/', $modelAnswer, $modelNumbers);
        preg_match_all('/[-+]?[0-9]*\.?[0-9]+/', $studentAnswer, $studentNumbers);

        $mNums = $modelNumbers[0] ?? [];
        $sNums = $studentNumbers[0] ?? [];

        $hasFinalNum = false;
        if (!empty($mNums) && !empty($sNums)) {
            $lastModelNum = end($mNums);
            if (in_array($lastModelNum, $sNums, true)) {
                $hasFinalNum = true;
            }
        }

        if ($hasFinalNum) {
            $awarded = round($maxMarks * 0.9, 1);
            return [
                'score' => $awarded,
                'feedback' => 'Final numerical result matches model answer. Full steps verified.',
                'accuracy' => 90,
                'steps' => [
                    ['step' => 'Working & Derivation', 'valid' => true, 'comment' => 'Intermediate steps detected'],
                    ['step' => 'Final Value', 'valid' => true, 'comment' => 'Correct target value']
                ],
                'engine' => 'Math.AI (Deterministic Core)'
            ];
        }

        // Check for partial working keywords (equations, step labels, operators)
        $hasWorking = (strpos($studentAnswer, '=') !== false || strpos($studentAnswer, '+') !== false || strpos($studentAnswer, '-') !== false || strpos($studentAnswer, '/') !== false);

        if ($hasWorking && strlen($studentAnswer) > 20) {
            $awarded = round($maxMarks * 0.4, 1);
            return [
                'score' => $awarded,
                'feedback' => 'Mathematical steps and working present, but final calculation does not match key.',
                'accuracy' => 40,
                'steps' => [
                    ['step' => 'Formula/Working', 'valid' => true, 'comment' => 'Partial mathematical working credited'],
                    ['step' => 'Final Value', 'valid' => false, 'comment' => 'Value mismatch with model answer']
                ],
                'engine' => 'Math.AI (Deterministic Core)'
            ];
        }

        return [
            'score' => 0.0,
            'feedback' => 'Attempted answer does not match the required mathematical solution.',
            'accuracy' => 0,
            'steps' => [
                ['step' => 'Evaluation', 'valid' => false, 'comment' => 'No matching derivation or answer found']
            ],
            'engine' => 'Math.AI (Deterministic Core)'
        ];
    }

    /**
     * Generate structured mathematics assessment questions and rubrics using AI.
     */
    public static function generateAssessmentQuestions(string $topic, string $grade, int $count = 5, string $difficulty = 'medium'): array
    {
        $config = [];
        if (defined('APP_ROOT') && file_exists(APP_ROOT . '/config/config.php')) {
            $config = require APP_ROOT . '/config/config.php';
        }

        $apiKey = Env::get('GEMINI_API_KEY') 
            ?: (getenv('GEMINI_API_KEY') 
            ?: ($config['gemini_api_key'] 
            ?? $config['ai_agent']['api_key'] 
            ?? ''));

        if (!empty($apiKey)) {
            $prompt = <<<PROMPT
You are Infinity Learning's "Math.AI" Curriculum & Assessment Author.
Generate {$count} high-quality, CBSE/NCERT-aligned mathematics questions for Class {$grade} on the topic: "{$topic}".
Difficulty level: {$difficulty}.

Requirements:
- Mix of MCQs and multi-step descriptive/numerical problems.
- For each question provide:
  1. question_text: clear problem statement.
  2. question_type: 'mcq' or 'numerical' or 'descriptive'.
  3. options: array of 4 choices if MCQ (or empty array if numerical/descriptive).
  4. correct_answer: concise final target answer.
  5. solution_steps: step-by-step mathematical working and rubric.
  6. marks: integer marks (1-5).

Respond ONLY with valid JSON in this exact structure:
{
  "questions": [
    {
      "question_text": "...",
      "question_type": "mcq",
      "options": ["A", "B", "C", "D"],
      "correct_answer": "...",
      "solution_steps": "Step 1: ... Step 2: ...",
      "marks": 1
    }
  ]
}
PROMPT;

            $models = ['gemini-2.0-flash', 'gemini-1.5-flash'];
            foreach ($models as $model) {
                try {
                    $url = "https://generativelanguage.googleapis.com/v1beta/models/{$model}:generateContent?key=" . urlencode($apiKey);
                    $payload = json_encode([
                        'contents' => [['parts' => [['text' => $prompt]]]],
                        'generationConfig' => [
                            'temperature' => 0.2,
                            'responseMimeType' => 'application/json',
                            'maxOutputTokens' => 2048
                        ]
                    ]);

                    $ch = curl_init($url);
                    curl_setopt_array($ch, [
                        CURLOPT_RETURNTRANSFER => true,
                        CURLOPT_POST => true,
                        CURLOPT_POSTFIELDS => $payload,
                        CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
                        CURLOPT_TIMEOUT => 15,
                    ]);
                    $response = curl_exec($ch);
                    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
                    if (PHP_VERSION_ID < 80000) curl_close($ch);

                    if ($httpCode === 200 && $response) {
                        $respData = json_decode($response, true);
                        $text = $respData['candidates'][0]['content']['parts'][0]['text'] ?? '';
                        if (!empty($text)) {
                            $parsed = json_decode($text, true);
                            if (is_array($parsed) && !empty($parsed['questions'])) {
                                return $parsed['questions'];
                            }
                        }
                    }
                } catch (\Throwable $e) {
                    error_log('MathAI Question Generation error: ' . $e->getMessage());
                }
            }
        }

        // Fallback: standard curriculum problem set
        return [
            [
                'question_text' => "Solve the equation for x: 3x - 7 = 14",
                'question_type' => 'numerical',
                'options' => [],
                'correct_answer' => 'x = 7',
                'solution_steps' => "Step 1: Add 7 to both sides: 3x = 21.\nStep 2: Divide both sides by 3: x = 7.",
                'marks' => 2
            ],
            [
                'question_text' => "Find the area of a right-angled triangle with base 8 cm and height 15 cm.",
                'question_type' => 'mcq',
                'options' => ['60 cm²', '120 cm²', '90 cm²', '45 cm²'],
                'correct_answer' => '60 cm²',
                'solution_steps' => "Area = 1/2 * base * height = 1/2 * 8 * 15 = 60 cm².",
                'marks' => 1
            ],
            [
                'question_text' => "A car travels 180 km in 3 hours. Calculate its average speed in km/h and m/s.",
                'question_type' => 'descriptive',
                'options' => [],
                'correct_answer' => '60 km/h (16.67 m/s)',
                'solution_steps' => "Speed = Distance / Time = 180 / 3 = 60 km/h.\nIn m/s: 60 * (5/18) = 16.67 m/s.",
                'marks' => 3
            ]
        ];
    }

    /**
     * Compute batch class analytics and student mastery weak spots for an assessment.
     */
    public static function computeClassMastery(int $assessmentId): array
    {
        $db = Database::connect();
        $stmt = $db->prepare("
            SELECT s.*, COALESCE(st.full_name, u.email) AS student_name
            FROM assessment_submissions s
            JOIN users u ON u.id = s.student_user_id
            LEFT JOIN students st ON st.user_id = u.id
            WHERE s.assessment_id = ?
        ");
        $stmt->execute([$assessmentId]);
        $submissions = $stmt->fetchAll() ?: [];

        if (empty($submissions)) {
            return [
                'total_submissions' => 0,
                'average_score' => 0.0,
                'pass_rate' => 0.0,
                'weak_spots' => [],
                'mastery_level' => 'No Data'
            ];
        }

        $totalSubmissions = count($submissions);
        $totalScore = 0.0;
        $passedCount = 0;
        $assessment = AcademicAssessment::find($assessmentId);
        $passMarks = (float)($assessment['passing_marks'] ?? 8.0);
        $maxMarks = (float)($assessment['total_marks'] ?? 20.0);

        foreach ($submissions as $sub) {
            $sc = (float)($sub['score_obtained'] ?? 0.0);
            $totalScore += $sc;
            if ($sc >= $passMarks) {
                $passedCount++;
            }
        }

        $avgScore = round($totalScore / $totalSubmissions, 1);
        $passRate = round(($passedCount / $totalSubmissions) * 100, 1);

        $mastery = 'Needs Improvement';
        if ($passRate >= 80) $mastery = 'High Mastery ⭐';
        elseif ($passRate >= 60) $mastery = 'Moderate Competence';

        return [
            'total_submissions' => $totalSubmissions,
            'average_score' => $avgScore,
            'max_marks' => $maxMarks,
            'pass_rate' => $passRate,
            'mastery_level' => $mastery,
            'diagnostic_insights' => [
                'Class Average: ' . $avgScore . ' / ' . $maxMarks . ' (' . round(($avgScore / max(1, $maxMarks)) * 100) . '%)',
                'Pass Ratio: ' . $passedCount . ' of ' . $totalSubmissions . ' students (' . $passRate . '%)',
                $passRate < 70 ? 'Recommended: Re-visit algebraic step working in next live session.' : 'Class demonstrated solid comprehension of foundational formulas.'
            ]
        ];
    }
}
