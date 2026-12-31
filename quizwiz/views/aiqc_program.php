<?php
declare(strict_types=1);

// Unified QuizWiz experience: redirect legacy /all-india-quiz-championship-2027 URL to the integrated AIQC 2027 section on the main QuizWiz page.
$host = strtolower((string)($_SERVER['HTTP_HOST'] ?? ''));
$target = str_starts_with($host, 'quizwiz.') ? '/#aiqc-2027' : '/quizwiz/courses#aiqc-2027';
header('Location: ' . $target, true, 302);
exit;
