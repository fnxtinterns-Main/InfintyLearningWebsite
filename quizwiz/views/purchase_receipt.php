<?php
declare(strict_types=1);

use App\AiqcCourseManager;
use App\Auth;
use App\Database;
use App\PurchaseReceipt;
use App\Storage;

Auth::requireLogin();
$user       = Auth::user();
$userId     = (int)$user['id'];
$role       = (string)($user['role'] ?? '');
$purchaseId = (int)($_GET['id'] ?? 0);
$type       = ($_GET['type'] ?? 'receipt') === 'evidence' ? 'evidence' : 'receipt';

if ($purchaseId <= 0) {
    http_response_code(404);
    echo 'Receipt not found.';
    exit;
}

$db = Database::connect();
AiqcCourseManager::ensureSchema($db);

$stmt = $db->prepare("SELECT * FROM course_purchases WHERE id = ? LIMIT 1");
$stmt->execute([$purchaseId]);
$p = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$p) {
    http_response_code(404);
    echo 'Receipt not found.';
    exit;
}

$isAdmin = Auth::isSuperAdmin() || ($role === 'admin' && ($user['status'] ?? '') === 'active');
$isOwner = ((int)$p['student_user_id'] === $userId);

if (!$isOwner && !$isAdmin) {
    http_response_code(403);
    echo 'Forbidden';
    exit;
}

if ($type === 'evidence') {
    $rel = (string)($p['evidence_path'] ?? '');
    $full = $rel !== '' ? Storage::resolvePrivate($rel) : null;
    if (!$full || !is_file($full)) {
        http_response_code(404);
        echo 'Evidence document not found.';
        exit;
    }
    $finfo = new \finfo(FILEINFO_MIME_TYPE);
    $mime  = (string)($finfo->file($full) ?: 'application/octet-stream');
    header('Content-Type: ' . $mime);
    header('X-Content-Type-Options: nosniff');
    header('Content-Disposition: inline; filename="' . basename($full) . '"');
    header('Content-Length: ' . (string)filesize($full));
    header('Cache-Control: private, no-store');
    readfile($full);
    exit;
}

if (($p['payment_status'] ?? '') !== 'paid' || !in_array((string)($p['verification_status'] ?? ''), ['auto_verified', 'verified'], true)) {
    http_response_code(403);
    echo 'Receipt is only available for verified, paid purchases.';
    exit;
}

$relPdf = (string)($p['receipt_pdf_path'] ?? '');
$fullPdf = $relPdf !== '' ? Storage::resolvePrivate($relPdf) : null;
if (!$fullPdf || !is_file($fullPdf)) {
    $included = [];
    if ($p['purchase_type'] === 'annual_aiqc') {
        $cSt = $db->prepare("SELECT title FROM aiverse_courses WHERE parent_course_id = ? AND course_kind = 'aiqc_monthly' ORDER BY aiqc_month_number ASC");
        $cSt->execute([(int)$p['course_id']]);
        $included = $cSt->fetchAll(PDO::FETCH_COLUMN);
    }
    $relPdf = (string)(PurchaseReceipt::generatePdf($db, $purchaseId, $included) ?? '');
    $fullPdf = $relPdf !== '' ? Storage::resolvePrivate($relPdf) : null;
}

if (!$fullPdf || !is_file($fullPdf)) {
    http_response_code(404);
    echo 'Receipt PDF unavailable.';
    exit;
}

header('Content-Type: application/pdf');
header('X-Content-Type-Options: nosniff');
header('Content-Disposition: inline; filename="' . basename($fullPdf) . '"');
header('Content-Length: ' . (string)filesize($fullPdf));
header('Cache-Control: private, no-store');
readfile($fullPdf);
exit;
