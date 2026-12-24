<?php
use App\Auth;
use App\Helper;
use App\School;

Auth::requireLogin();

// Pending users can't reach the dashboard.
$user = Auth::user();
if (!$user || in_array($user['status'] ?? '', ['rejected', 'suspended'], true)) {
    Auth::logout();
    Helper::redirect('/login');
}
if (($user['status'] ?? '') === 'pending') {
    Helper::redirect('/pending-approval');
}

$role = Auth::role();

switch ($role) {
    case 'student':
        if (School::isAiverse((int)($user['school_id'] ?? 0))) {
            require \App\Helper::view('aiverse/dashboard.php');
        } elseif (School::isQuizWiz((int)($user['school_id'] ?? 0))) {
            require \App\Helper::view('quizwiz/dashboard.php');
        } elseif (School::isMathAI((int)($user['school_id'] ?? 0))) {
            require \App\Helper::view('mathai/dashboard.php');
        } else {
            require \App\Helper::view('student/dashboard.php');
        }
        break;
    case 'teacher': require \App\Helper::view('teacher/dashboard.php'); break;
    case 'parent':  Helper::redirect('/parent-pass'); break;
    case 'admin':
        // Super admin (no school) → /admin; school admin → /school (sub-task E)
        Helper::redirect(empty($user['school_id']) ? '/admin' : '/school');
        break;
    default:
        Helper::redirect('/login');
}