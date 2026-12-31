<?php
declare(strict_types=1);

use App\AiqcVerification;
use App\Auth;
use App\Database;
use App\Storage;

Auth::requireLogin();
$user   = Auth::user();
$userId = (int)$user['id'];
$role   = (string)($user['role'] ?? '');
$docId  = (int)($_GET['id'] ?? 0);

if ($docId <= 0) {
    http_response_code(404);
    echo 'Document not found.';
    exit;
}

$db = Database::connect();
AiqcVerification::ensureTables($db);

$stmt = $db->prepare("SELECT * FROM aiqc_verification_documents WHERE id = ? LIMIT 1");
$stmt->execute([$docId]);
$doc = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$doc) {
    http_response_code(404);
    echo 'Document not found.';
    exit;
}

$isAdmin = Auth::isSuperAdmin() || ($role === 'admin' && ($user['status'] ?? '') === 'active');
$isOwner = ((int)$doc['student_user_id'] === $userId);

if (!$isOwner && !$isAdmin) {
    http_response_code(403);
    echo 'Forbidden';
    exit;
}

$fullPath = Storage::resolvePrivate((string)$doc['storage_path']);
if (!$fullPath || !is_file($fullPath)) {
    http_response_code(404);
    echo 'Document file missing.';
    exit;
}

$mime = (string)($doc['mime_type'] ?: 'application/octet-stream');
$name = preg_replace('/[^a-zA-Z0-9._-]/', '_', (string)($doc['original_name'] ?: 'document'));

header('Content-Type: ' . $mime);
header('X-Content-Type-Options: nosniff');
header('Content-Disposition: inline; filename="' . $name . '"');
header('Content-Length: ' . (string)filesize($fullPath));
header('Cache-Control: private, no-store');
readfile($fullPath);
exit;
