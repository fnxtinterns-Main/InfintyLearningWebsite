<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("CLI only.\n");
}

$execute = in_array('--execute', $argv ?? [], true);
$baseShared = dirname(__DIR__);
if (!defined('BASE_PATH')) {
    define('BASE_PATH', $baseShared);
}
require_once $baseShared . '/vendor/autoload.php';
require_once $baseShared . '/src/Database.php';

$db = \App\Database::connect();
$targetEmails = [
    'nishant012543@gmail.com',
    'masoom69n@gmail.com',
    'ns336759@gmail.com',
];

$in = implode(',', array_fill(0, count($targetEmails), '?'));
$stmt = $db->prepare("SELECT id, email, role, status FROM users WHERE email IN ($in)");
$stmt->execute($targetEmails);
$users = $stmt->fetchAll(PDO::FETCH_ASSOC);

$activeAdmins = (int)$db->query("SELECT COUNT(*) FROM users WHERE role = 'admin' AND status = 'active'")->fetchColumn();
$targetActiveAdmins = 0;
foreach ($users as $u) {
    if (($u['role'] ?? '') === 'admin' && ($u['status'] ?? '') === 'active') {
        $targetActiveAdmins++;
    }
}
if ($activeAdmins - $targetActiveAdmins < 1) {
    fwrite(STDERR, "ABORT: Removing target accounts would leave zero active administrators.\n");
    exit(2);
}

echo ($execute ? "[EXECUTE]" : "[DRY-RUN]") . " Matched users: " . count($users) . ", active admins remaining after cleanup: " . ($activeAdmins - $targetActiveAdmins) . "\n";

if (!$execute) {
    foreach ($users as $u) {
        $uid = (int)$u['id'];
        $pt = (int)$db->query("SELECT COUNT(*) FROM payment_transactions WHERE user_id = {$uid}")->fetchColumn();
        $cp = (int)$db->query("SELECT COUNT(*) FROM course_purchases WHERE student_user_id = {$uid}")->fetchColumn();
        $mode = ($pt > 0 || $cp > 0) ? 'ANONYMISE_PRESERVE_FINANCIAL' : 'DELETE_ACCOUNT';
        echo "  - uid={$uid} role={$u['role']} pt={$pt} cp={$cp} -> {$mode}\n";
    }
    exit(0);
}

$db->beginTransaction();
try {
    foreach ($users as $u) {
        $uid = (int)$u['id'];
        $pt = (int)$db->query("SELECT COUNT(*) FROM payment_transactions WHERE user_id = {$uid}")->fetchColumn();
        $cp = (int)$db->query("SELECT COUNT(*) FROM course_purchases WHERE student_user_id = {$uid}")->fetchColumn();

        // Invalidate sessions, tokens, and active enrollments
        foreach ([
            "DELETE FROM user_sessions WHERE user_id = ?",
            "DELETE FROM password_resets WHERE user_id = ?",
            "DELETE FROM students WHERE user_id = ?",
            "DELETE FROM teachers WHERE user_id = ?",
            "UPDATE aiverse_enrollments SET status = 'cancelled' WHERE student_user_id = ? AND status != 'cancelled'",
        ] as $sql) {
            try {
                $db->prepare($sql)->execute([$uid]);
            } catch (\Throwable $e) {
            }
        }

        $hasSessionVer = (bool)$db->query("SHOW COLUMNS FROM users LIKE 'session_version'")->fetch();
        if ($pt > 0 || $cp > 0) {
            $anonEmail = 'anonymized_user_' . $uid . '_' . bin2hex(random_bytes(3)) . '@removed.invalid';
            $unusableHash = '!REMOVED_' . bin2hex(random_bytes(24));
            $svClause = $hasSessionVer ? ', session_version = session_version + 1' : '';
            $db->prepare("
                UPDATE users
                SET email = ?, phone = '', password_hash = ?, status = 'suspended'{$svClause}
                WHERE id = ?
            ")->execute([$anonEmail, $unusableHash, $uid]);
            echo "  - uid={$uid}: anonymised (financial records preserved: pt={$pt}, cp={$cp})\n";
        } else {
            $db->prepare("DELETE FROM users WHERE id = ?")->execute([$uid]);
            echo "  - uid={$uid}: deleted (no financial records)\n";
        }
    }

    // Remove matching bpsc_users rows if table exists
    try {
        $bDel = $db->prepare("DELETE FROM bpsc_users WHERE email IN ($in)");
        $bDel->execute($targetEmails);
        if ($bDel->rowCount() > 0) {
            echo "  - bpsc_users removed: " . $bDel->rowCount() . "\n";
        }
    } catch (\Throwable $e) {
    }

    // Anonymise exact target emails in audit_logs.metadata
    try {
        $selAudit = $db->query("SELECT id, metadata FROM audit_logs WHERE metadata IS NOT NULL");
        $upAudit = $db->prepare("UPDATE audit_logs SET metadata = ? WHERE id = ?");
        $updatedAudit = 0;
        while ($row = $selAudit->fetch(PDO::FETCH_ASSOC)) {
            $meta = (string)$row['metadata'];
            $newMeta = str_ireplace($targetEmails, '[removed-account]', $meta);
            if ($newMeta !== $meta) {
                $upAudit->execute([$newMeta, (int)$row['id']]);
                $updatedAudit++;
            }
        }
        if ($updatedAudit > 0) {
            echo "  - audit_logs.metadata anonymised: {$updatedAudit} rows\n";
        }
    } catch (\Throwable $e) {
    }

    $db->commit();
    echo "CLEANUP_COMMITTED\n";
} catch (\Throwable $e) {
    if ($db->inTransaction()) {
        $db->rollBack();
    }
    fwrite(STDERR, "FAILED: " . $e->getMessage() . "\n");
    exit(1);
}
