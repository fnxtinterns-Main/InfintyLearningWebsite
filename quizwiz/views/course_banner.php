<?php
declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/shared/src/Database.php';
require_once dirname(__DIR__, 2) . '/shared/src/Storage.php';
require_once dirname(__DIR__) . '/src/AiqcCourseManager.php';

$courseId = (int)($_GET['course_id'] ?? 0);
if ($courseId <= 0) {
    http_response_code(400);
    exit;
}

$db = \App\Database::connect();
\App\AiqcCourseManager::ensureSchema($db);

$stmt = $db->prepare("SELECT id, title, course_kind, aiqc_month_number, banner_storage_path, thumbnail_url FROM aiverse_courses WHERE id = ? LIMIT 1");
$stmt->execute([$courseId]);
$course = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$course) {
    http_response_code(404);
    exit;
}

$relPath = trim((string)($course['banner_storage_path'] ?? ''));
if ($relPath !== '') {
    $baseDir = realpath(\App\Storage::privateRoot() . DIRECTORY_SEPARATOR . 'course_banners');
    $full = realpath(\App\Storage::privateRoot() . DIRECTORY_SEPARATOR . str_replace(['/', '\\'], DIRECTORY_SEPARATOR, ltrim($relPath, '/\\')));
    if ($baseDir !== false && $full !== false && strpos($full, $baseDir . DIRECTORY_SEPARATOR) === 0 && is_file($full)) {
        $finfo = new \finfo(FILEINFO_MIME_TYPE);
        $mime = (string)$finfo->file($full);
        if (in_array($mime, ['image/jpeg', 'image/png', 'image/webp'], true)) {
            header('Content-Type: ' . $mime);
            header('Content-Length: ' . (string)filesize($full));
            header('X-Content-Type-Options: nosniff');
            header('Cache-Control: no-cache, must-revalidate');
            readfile($full);
            exit;
        }
    }
}

$thumbUrl = trim((string)($course['thumbnail_url'] ?? ''));
if ($thumbUrl !== '' && str_starts_with($thumbUrl, '/uploads/courses/')) {
    $uploadsBase = realpath(dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'public_html' . DIRECTORY_SEPARATOR . 'uploads' . DIRECTORY_SEPARATOR . 'courses');
    $thumbFull = realpath(dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'public_html' . str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $thumbUrl));
    if ($uploadsBase !== false && $thumbFull !== false && strpos($thumbFull, $uploadsBase . DIRECTORY_SEPARATOR) === 0 && is_file($thumbFull)) {
        $finfo = new \finfo(FILEINFO_MIME_TYPE);
        $mime = (string)$finfo->file($thumbFull);
        if (in_array($mime, ['image/jpeg', 'image/png', 'image/webp'], true)) {
            header('Content-Type: ' . $mime);
            header('Content-Length: ' . (string)filesize($thumbFull));
            header('X-Content-Type-Options: nosniff');
            header('Cache-Control: no-cache, must-revalidate');
            readfile($thumbFull);
            exit;
        }
    }
}

$title = htmlspecialchars((string)$course['title'], ENT_XML1 | ENT_QUOTES, 'UTF-8');
$isAnnual = ($course['course_kind'] ?? '') === 'aiqc_annual';
$subtitle = $isAnnual
    ? 'ANNUAL CHAMPIONSHIP PACKAGE · JAN – DEC 2027'
    : 'AIQC 2027 MONTHLY CHALLENGER';
$bg1 = $isAnnual ? '#0f172a' : '#1e293b';
$bg2 = $isAnnual ? '#1e3a8a' : '#0f766e';
$accent = $isAnnual ? '#f59e0b' : '#38bdf8';

header('Content-Type: image/svg+xml; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: public, max-age=300');
echo <<<SVG
<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 1200 630" width="1200" height="630">
  <defs>
    <linearGradient id="g" x1="0" y1="0" x2="1" y2="1">
      <stop offset="0%" stop-color="{$bg1}"/>
      <stop offset="100%" stop-color="{$bg2}"/>
    </linearGradient>
  </defs>
  <rect width="1200" height="630" fill="url(#g)"/>
  <circle cx="1050" cy="120" r="180" fill="{$accent}" opacity="0.12"/>
  <circle cx="140" cy="540" r="220" fill="{$accent}" opacity="0.08"/>
  <rect x="64" y="64" width="1072" height="502" rx="24" fill="none" stroke="{$accent}" stroke-opacity="0.35" stroke-width="2"/>
  <text x="104" y="160" fill="{$accent}" font-family="Arial, sans-serif" font-size="24" font-weight="700" letter-spacing="3">{$subtitle}</text>
  <text x="104" y="290" fill="#ffffff" font-family="Arial, sans-serif" font-size="48" font-weight="800">{$title}</text>
  <text x="104" y="365" fill="#cbd5e1" font-family="Arial, sans-serif" font-size="24">Infinity Learning · QuizWiz National Championship</text>
  <rect x="104" y="440" width="290" height="54" rx="27" fill="{$accent}"/>
  <text x="249" y="475" text-anchor="middle" fill="#0f172a" font-family="Arial, sans-serif" font-size="20" font-weight="700">quizwiz.infintylearning.net</text>
</svg>
SVG;
