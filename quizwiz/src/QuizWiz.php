<?php
declare(strict_types=1);

namespace App;

use DOMDocument;
use DOMXPath;
use ZipArchive;

final class QuizWiz
{
    /**
     * Parse a Quiz-Wiz formatted Word (.docx) document.
     * Extracts questions, multiple choice options, answers, solutions, marks, and diagrams/images.
     *
     * @param string $docxPath Full filesystem path to the uploaded .docx file.
     * @param string|null $uploadDir Web-accessible directory to store extracted images.
     * @return array List of parsed question arrays.
     */
    public static function parseDocx(string $docxPath, ?string $uploadDir = null): array
    {
        if (!file_exists($docxPath)) {
            throw new \InvalidArgumentException("Quiz-Wiz document not found: $docxPath");
        }

        if (!$uploadDir) {
            $base = defined('PUBLIC_PATH') ? PUBLIC_PATH : (defined('BASE_PATH') ? BASE_PATH . '/../public_html' : dirname(__DIR__) . '/../public_html');
            $uploadDir = $base . '/uploads/questions/quizwiz';
        }
        if (!is_dir($uploadDir)) {
            mkdir($uploadDir, 0755, true);
        }

        $zip = new ZipArchive();
        if ($zip->open($docxPath) !== true) {
            throw new \RuntimeException("Unable to read .docx archive. Ensure file is a valid Word document.");
        }

        $documentXml = $zip->getFromName('word/document.xml');
        $relsXml = $zip->getFromName('word/_rels/document.xml.rels');

        if (!$documentXml) {
            $zip->close();
            throw new \RuntimeException("Invalid .docx file: word/document.xml missing.");
        }

        // Map relationship IDs (e.g. rId4 -> media/image1.jpg)
        $relMap = [];
        if ($relsXml) {
            $relsDom = new DOMDocument();
            @$relsDom->loadXML($relsXml);
            $relsXpath = new DOMXPath($relsDom);
            $relsXpath->registerNamespace('rel', 'http://schemas.openxmlformats.org/package/2006/relationships');
            $relNodes = $relsXpath->query('//rel:Relationship');
            foreach ($relNodes as $rNode) {
                $id = $rNode->getAttribute('Id');
                $target = $rNode->getAttribute('Target');
                if ($id && $target) {
                    $relMap[$id] = $target;
                }
            }
        }

        $dom = new DOMDocument();
        @$dom->loadXML($documentXml);
        $xpath = new DOMXPath($dom);
        $xpath->registerNamespace('w', 'http://schemas.openxmlformats.org/wordprocessingml/2006/main');
        $xpath->registerNamespace('a', 'http://schemas.openxmlformats.org/drawingml/2006/main');
        $xpath->registerNamespace('r', 'http://schemas.openxmlformats.org/officeDocument/2006/relationships');

        $tables = $xpath->query('//w:tbl');
        $parsedQuestions = [];

        foreach ($tables as $tbl) {
            $rows = $xpath->query('.//w:tr', $tbl);
            $qData = [
                'question_text'  => '',
                'question_type'  => 'mcq',
                'options'        => [],
                'correct_answer' => '',
                'explanation'    => '',
                'marks'          => 1.0,
                'negative_marks' => 0.0,
                'image_url'      => null,
                'difficulty'     => 'medium',
            ];

            foreach ($rows as $row) {
                $cells = $xpath->query('.//w:tc', $row);
                if ($cells->length === 0) continue;

                $firstCol = trim(preg_replace('/\s+/', ' ', $cells->item(0)->textContent));
                $secondCol = $cells->length > 1 ? trim(preg_replace('/\s+/', ' ', $cells->item(1)->textContent)) : '';
                $thirdCol  = $cells->length > 2 ? trim(preg_replace('/\s+/', ' ', $cells->item(2)->textContent)) : '';

                // Check for embedded images in any cell of this row
                $blips = $xpath->query('.//a:blip/@r:embed', $row);
                if ($blips->length > 0 && empty($qData['image_url'])) {
                    $relId = $blips->item(0)->nodeValue;
                    if (!empty($relMap[$relId])) {
                        $zipImagePath = 'word/' . ltrim($relMap[$relId], '/');
                        $imgContent = $zip->getFromName($zipImagePath);
                        if ($imgContent && @getimagesizefromstring($imgContent) !== false) {
                            $ext = strtolower(pathinfo($zipImagePath, PATHINFO_EXTENSION));
                            if (!in_array($ext, ['jpg', 'jpeg', 'png', 'gif', 'webp'], true)) {
                                $ext = 'jpg';
                            }
                            $imgName = 'qw_' . bin2hex(random_bytes(6)) . '.' . $ext;
                            if (file_put_contents($uploadDir . '/' . $imgName, $imgContent) !== false) {
                                $qData['image_url'] = '/uploads/questions/quizwiz/' . $imgName;
                            }
                        }
                    }
                }

                $key = strtolower($firstCol);
                if (str_starts_with($key, 'question')) {
                    $qData['question_text'] = $secondCol;
                } elseif (str_starts_with($key, 'type')) {
                    $qType = strtolower($secondCol);
                    $qData['question_type'] = ($qType === 'multiple_choice' || $qType === 'mcq') ? 'mcq' : 'mcq';
                } elseif (str_starts_with($key, 'option')) {
                    if ($secondCol !== '') {
                        $qData['options'][] = $secondCol;
                        $isCorrect = (stripos($thirdCol, 'incorrect') === false && stripos($thirdCol, 'correct') !== false);
                        if ($isCorrect && $qData['correct_answer'] === '') {
                            $qData['correct_answer'] = $secondCol;
                        }
                    }
                } elseif (str_starts_with($key, 'solution') || str_starts_with($key, 'explanation')) {
                    $qData['explanation'] = $secondCol;
                } elseif (str_starts_with($key, 'mark')) {
                    if (!empty($secondCol) && is_numeric($secondCol)) {
                        $qData['marks'] = (float)$secondCol;
                    }
                    if (!empty($thirdCol) && is_numeric($thirdCol)) {
                        $qData['negative_marks'] = (float)$thirdCol;
                    }
                }
            }

            if ($qData['question_text'] !== '') {
                // If correct answer was not explicitly tagged, default to first option
                if ($qData['correct_answer'] === '' && !empty($qData['options'])) {
                    $qData['correct_answer'] = $qData['options'][0];
                }
                $parsedQuestions[] = $qData;
            }
        }

        $zip->close();
        return $parsedQuestions;
    }

    /**
     * Parse raw text containing Quiz-Wiz tabular questions.
     * Supports pipe-separated (|) and tab-separated formats.
     */
    public static function parseText(string $rawText): array
    {
        // If text is comma-separated CSV, route to parseCsv
        if (strpos($rawText, ',') !== false && strpos($rawText, '|') === false) {
            return self::parseCsv($rawText);
        }

        $lines = preg_split('/\r\n|\r|\n/', trim($rawText));
        $questions = [];
        $current = null;

        foreach ($lines as $line) {
            $line = trim($line);
            if (empty($line)) continue;

            // Split by pipe or tab
            $parts = array_map('trim', preg_split('/[|\t]/', $line));
            if (count($parts) === 0) continue;

            $field = strtolower($parts[0]);

            if (str_starts_with($field, 'question')) {
                if ($current && $current['question_text'] !== '') {
                    if ($current['correct_answer'] === '' && !empty($current['options'])) {
                        $current['correct_answer'] = $current['options'][0];
                    }
                    $questions[] = $current;
                }
                $current = [
                    'question_text'  => $parts[1] ?? '',
                    'question_type'  => 'mcq',
                    'options'        => [],
                    'correct_answer' => '',
                    'explanation'    => '',
                    'marks'          => 1.0,
                    'negative_marks' => 0.0,
                    'image_url'      => null,
                    'difficulty'     => 'medium',
                ];
            } elseif ($current) {
                if (str_starts_with($field, 'type')) {
                    $current['question_type'] = 'mcq';
                } elseif (str_starts_with($field, 'option')) {
                    $optText = $parts[1] ?? '';
                    if ($optText !== '') {
                        $current['options'][] = $optText;
                        $status = strtolower($parts[2] ?? '');
                        if (stripos($status, 'incorrect') === false && stripos($status, 'correct') !== false) {
                            $current['correct_answer'] = $optText;
                        }
                    }
                } elseif (str_starts_with($field, 'solution') || str_starts_with($field, 'explanation')) {
                    $current['explanation'] = $parts[1] ?? '';
                } elseif (str_starts_with($field, 'mark')) {
                    if (isset($parts[1]) && is_numeric($parts[1])) {
                        $current['marks'] = (float)$parts[1];
                    }
                    if (isset($parts[2]) && is_numeric($parts[2])) {
                        $current['negative_marks'] = (float)$parts[2];
                    }
                }
            }
        }

        if ($current && $current['question_text'] !== '') {
            if ($current['correct_answer'] === '' && !empty($current['options'])) {
                $current['correct_answer'] = $current['options'][0];
            }
            $questions[] = $current;
        }

        return $questions;
    }

    /**
     * Parse CSV file or text conforming to the Nov 6th Quiz-Wiz tabular specification.
     */
    public static function parseCsv(string $csvContentOrPath): array
    {
        if (file_exists($csvContentOrPath)) {
            $handle = fopen($csvContentOrPath, 'r');
        } else {
            $handle = fopen('php://memory', 'r+');
            fwrite($handle, $csvContentOrPath);
            rewind($handle);
        }

        if (!$handle) return [];

        $questions = [];
        $current = null;

        while (($row = fgetcsv($handle)) !== false) {
            if (empty($row) || empty(trim(implode('', $row)))) continue;
            $field = strtolower(trim((string)($row[0] ?? '')));
            $val1  = trim((string)($row[1] ?? ''));
            $val2  = trim((string)($row[2] ?? ''));

            if (str_starts_with($field, 'question')) {
                if ($current && $current['question_text'] !== '') {
                    if ($current['correct_answer'] === '' && !empty($current['options'])) {
                        $current['correct_answer'] = $current['options'][0];
                    }
                    $questions[] = $current;
                }
                $current = [
                    'question_text'  => $val1,
                    'question_type'  => 'mcq',
                    'options'        => [],
                    'correct_answer' => '',
                    'explanation'    => '',
                    'marks'          => 1.0,
                    'negative_marks' => 0.0,
                    'image_url'      => null,
                    'difficulty'     => 'medium',
                ];
            } elseif ($current) {
                if (str_starts_with($field, 'type')) {
                    $current['question_type'] = 'mcq';
                } elseif (str_starts_with($field, 'option')) {
                    if (!empty($val1)) {
                        $current['options'][] = $val1;
                        if (stripos($val2, 'incorrect') === false && stripos($val2, 'correct') !== false) {
                            $current['correct_answer'] = $val1;
                        }
                    }
                } elseif (str_starts_with($field, 'solution') || str_starts_with($field, 'explanation')) {
                    $current['explanation'] = $val1;
                } elseif (str_starts_with($field, 'mark')) {
                    if (is_numeric($val1)) $current['marks'] = (float)$val1;
                    if (is_numeric($val2)) $current['negative_marks'] = (float)$val2;
                }
            }
        }
        fclose($handle);

        if ($current && $current['question_text'] !== '') {
            if ($current['correct_answer'] === '' && !empty($current['options'])) {
                $current['correct_answer'] = $current['options'][0];
            }
            $questions[] = $current;
        }

        return $questions;
    }

    /**
     * Import an array of parsed Quiz-Wiz questions into the QuestionBank database.
     * Optionally automatically builds a ready-to-print Question Paper / Assessment.
     */
    public static function importQuestions(
        array $questions,
        int $teacherId,
        ?int $schoolId,
        int $subjectId,
        ?string $classLevel = 'Class 8',
        bool $buildQuestionPaper = false,
        ?string $paperTitle = null
    ): array {
        QuestionBank::ensureTable();
        QuestionBank::ensureImageColumn();
        QuestionBank::ensureNegativeMarksColumn();

        $savedIds = [];
        $savedQuestions = [];

        foreach ($questions as $q) {
            if (empty($q['question_text'])) continue;

            $q['subject_id']  = $subjectId;
            $q['class_level'] = $classLevel ?: 'Class 8';
            $q['difficulty']  = $q['difficulty'] ?? 'medium';

            $id = QuestionBank::create($q, $teacherId, $schoolId);
            if ($id > 0) {
                $savedIds[] = $id;
                $q['id'] = $id;
                $savedQuestions[] = $q;
            }
        }

        $assessmentId = null;
        if ($buildQuestionPaper && !empty($savedQuestions)) {
            $assessmentId = self::createQuestionPaper(
                $savedQuestions,
                $teacherId,
                $schoolId,
                $subjectId,
                $classLevel ?: 'Class 8',
                $paperTitle
            );
        }

        return [
            'imported'      => count($savedIds),
            'ids'           => $savedIds,
            'assessment_id' => $assessmentId,
        ];
    }

    /**
     * Create an Academic Assessment (Question Paper) directly from imported questions.
     */
    public static function createQuestionPaper(
        array $savedQuestionData,
        int $teacherId,
        ?int $schoolId,
        int $subjectId,
        string $classLevel,
        ?string $customTitle = null
    ): int {
        AcademicAssessment::ensureTable();

        $totalMarks = 0.0;
        foreach ($savedQuestionData as $q) {
            $totalMarks += (float)($q['marks'] ?? 1.0);
        }
        $passingMarks = round($totalMarks * 0.4, 1);

        $db = Database::connect();
        $subStmt = $db->prepare("SELECT name FROM subjects WHERE id = ? LIMIT 1");
        $subStmt->execute([$subjectId]);
        $subName = $subStmt->fetchColumn() ?: 'General Knowledge';

        $title = $customTitle ?: "{$subName} Examination Paper ({$classLevel})";

        return AcademicAssessment::create([
            'teacher_user_id' => $teacherId,
            'school_id'       => $schoolId,
            'class_level'     => $classLevel,
            'subject_id'      => $subjectId,
            'title'           => $title,
            'assessment_type' => 'unit_test',
            'total_marks'     => $totalMarks ?: 20.0,
            'passing_marks'   => $passingMarks ?: 8.0,
            'duration_minutes'=> 60,
            'instructions'    => "1. All questions are compulsory.\n2. Note negative marking penalty for incorrect responses.\n3. Verify all options before final submission.",
            'questions'       => $savedQuestionData,
            'status'          => 'published'
        ], $teacherId, $schoolId);
    }
}
