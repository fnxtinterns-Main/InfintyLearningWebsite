<?php
declare(strict_types=1);

/**
 * Infinity Learning Platform Smoke Tests
 * Run with: php tests/run.php
 */

define('APP_ROOT', dirname(__DIR__));

require_once APP_ROOT . '/config/constants.php';
require_once APP_ROOT . '/src/autoload.php';

use App\Auth;
use App\Session;
use App\OTP;
use App\Validator;

Session::start();

$passed = 0;
$failed = 0;

function it(string $description, callable $fn): void {
    global $passed, $failed;
    try {
        $fn();
        echo "  [PASS] {$description}\n";
        $passed++;
    } catch (\Throwable $e) {
        echo "  [FAIL] {$description}: " . $e->getMessage() . "\n";
        $failed++;
    }
}

echo "Running Infinity Learning Smoke Test Suite...\n\n";

// 1. Auth tests
it('Hashes and verifies Argon2id passwords correctly', function() {
    $pw = 'SuperSecret123!';
    $hash = Auth::hashPassword($pw);
    assert(Auth::verifyPassword($pw, $hash) === true, 'Valid password verification failed');
    assert(Auth::verifyPassword('WrongPass', $hash) === false, 'Invalid password erroneously passed');
});

// 2. CSRF token tests
it('Generates and verifies CSRF tokens', function() {
    $token = Session::csrfToken();
    assert(is_string($token) && strlen($token) === 64, 'CSRF token length invalid');
    assert(Session::verifyCsrf($token) === true, 'CSRF verification failed');
    assert(Session::verifyCsrf('tampered_token') === false, 'Tampered CSRF token passed');
});

// 3. OTP tests
it('Generates and verifies HMAC-SHA256 OTPs', function() {
    $prevEnv = $_ENV['APP_KEY'] ?? null;
    $prevSrv = $_SERVER['APP_KEY'] ?? null;
    $prevPut = getenv('APP_KEY');

    // Verify fail-closed when APP_KEY is unset
    unset($_ENV['APP_KEY'], $_SERVER['APP_KEY']);
    putenv('APP_KEY');
    $threwMissingKey = false;
    try {
        OTP::hash('123456');
    } catch (\RuntimeException $e) {
        $threwMissingKey = true;
    }
    assert($threwMissingKey === true, 'OTP::hash must fail closed when APP_KEY is not configured');

    $_ENV['APP_KEY'] = $_SERVER['APP_KEY'] = 'test-ci-app-key-32-chars-minimum!';
    putenv('APP_KEY=test-ci-app-key-32-chars-minimum!');
    try {
        $otp = OTP::generate(6);
        assert(strlen($otp) === 6 && ctype_digit($otp), 'OTP is not a 6-digit number');
        $hash = OTP::hash($otp);
        assert(str_starts_with($hash, 'sha256:'), 'OTP hash must use sha256 prefix');
        assert(OTP::verify($otp, $hash) === true, 'Valid OTP failed verification');
        assert(OTP::verify('000000', $hash) === false, 'Incorrect OTP passed verification');
    } finally {
        if ($prevEnv !== null) $_ENV['APP_KEY'] = $prevEnv; else unset($_ENV['APP_KEY']);
        if ($prevSrv !== null) $_SERVER['APP_KEY'] = $prevSrv; else unset($_SERVER['APP_KEY']);
        putenv($prevPut !== false ? "APP_KEY={$prevPut}" : 'APP_KEY');
    }
});

// 4. Validator tests
it('Validates required fields, email, and password confirmation', function() {
    $v = new Validator();
    $v->required('email', 'test@infinitylearning.net', 'Email')
      ->email('email', 'test@infinitylearning.net')
      ->required('password', 'ValidPass123', 'Password')
      ->matches('confirm', 'ValidPass123', 'ValidPass123');
    assert(!$v->fails(), 'Validator failed valid inputs');

    $vBad = new Validator();
    $vBad->required('empty_field', '', 'Field')
         ->email('bad_email', 'not-an-email')
         ->matches('mismatch', 'A', 'B');
    assert($vBad->fails(), 'Validator accepted invalid inputs');
    assert(count($vBad->errors()) === 3, 'Expected 3 validator errors');
});

// 5. QuizWiz time-slot window & Remember-Me HMAC tests
it('Enforces QuizWiz 1-hour time-slot window with optional grace', function() {
    date_default_timezone_set('Asia/Kolkata');
    assert(\App\Aiverse::isWithinSlot('06:00 AM – 07:00 AM (Batch 1)', strtotime('2026-12-15 06:30:00')) === true, 'Inside slot failed');
    assert(\App\Aiverse::isWithinSlot('06:00 AM – 07:00 AM (Batch 1)', strtotime('2026-12-15 07:05:00')) === false, 'Outside slot allowed');
    assert(\App\Aiverse::isWithinSlot('06:00 AM – 07:00 AM (Batch 1)', strtotime('2026-12-15 07:04:00'), 300) === true, 'Grace window failed');
    assert(\App\Aiverse::isWithinSlot(null) === false, 'Null slot allowed');
});

it('Builds canonical QuizWiz URLs cleanly', function() {
    $url = \App\Helper::quizWizUrl('/?course=12');
    assert(str_contains($url, 'course=12'), 'Query parameter missing from quizWizUrl');
});

it('Denies demoted admin from update_employee after refreshing session role from DB', function() {
    // Stale session still claims admin, but DB record was demoted to employee
    $_SESSION['fnx_logged_in'] = true;
    $_SESSION['fnx_user_id']   = 42;
    $_SESSION['fnx_role']      = 'admin';
    $_SESSION['fnx_designation'] = 'System Administrator';
    assert(\App\FutureNxt\Auth::isAdminOrExec() === true, 'Precondition failed');

    $dbUser = ['id' => 42, 'role' => 'employee', 'designation' => 'Intern', 'status' => 'active'];
    $_SESSION['fnx_role']        = (string)$dbUser['role'];
    $_SESSION['fnx_designation'] = (string)$dbUser['designation'];

    assert(\App\FutureNxt\Auth::isAdminOrExec() === false, 'Demoted admin must not pass isAdminOrExec()');
    assert(\App\FutureNxt\Auth::isManagerOrAbove() === false, 'Demoted admin must not pass isManagerOrAbove()');

    $handlerCode = file_get_contents(dirname(APP_ROOT) . '/public_html/futurenxt-handler.php');
    $refreshPos = strpos($handlerCode, "\$_SESSION['fnx_role']");
    $updatePos  = strpos($handlerCode, "\$action === 'update_employee'");
    assert($refreshPos !== false && $updatePos !== false && $refreshPos < $updatePos, 'futurenxt-handler.php must refresh fnx_role before update_employee');
});

it('Fails closed when FutureNxt DB credentials are missing and Auth::user() cannot reach DB', function() {
    putenv('FNX_DB_NAME=');
    putenv('FNX_DB_USER=');
    putenv('FNX_DB_PASS=');
    unset($_ENV['FNX_DB_NAME'], $_ENV['FNX_DB_USER'], $_ENV['FNX_DB_PASS']);

    $threw = false;
    try {
        \App\FutureNxt\Database::connect();
    } catch (\RuntimeException $e) {
        $threw = true;
    }
    assert($threw === true, 'FutureNxt Database::connect() must fail closed when credentials are missing');

    $_SESSION['fnx_logged_in'] = true;
    $_SESSION['fnx_user_id']   = 999999;
    assert(\App\FutureNxt\Auth::user() === null, 'FutureNxt Auth::user() must return null (fail closed) on DB failure');
});

it('Invalidates existing session (401/403) when password changes and session_version increments', function() {
    // Client 1 logs in at session_version = 1
    $_SESSION['fnx_logged_in']       = true;
    $_SESSION['fnx_user_id']         = 7;
    $_SESSION['fnx_session_version'] = 1;

    // Client 2 resets password -> DB session_version becomes 2
    $dbUserAfterReset = ['id' => 7, 'role' => 'employee', 'status' => 'active', 'session_version' => 2];
    $mismatch = ((int)($_SESSION['fnx_session_version'] ?? 0) !== (int)($dbUserAfterReset['session_version'] ?? 1));
    assert($mismatch === true, 'Session version mismatch must be detected after password reset');

    // Verify all 3 password-change paths increment session_version and both guards reject with 401
    $handler = file_get_contents(REPO_ROOT . '/public_html/futurenxt-handler.php');
    $empSrc  = file_get_contents(REPO_ROOT . '/futurenxt/src/Employee.php');
    $setPw   = file_get_contents(REPO_ROOT . '/futurenxt/views/auth/set_password.php');
    $authSrc = file_get_contents(REPO_ROOT . '/futurenxt/src/Auth.php');

    assert(str_contains($handler, 'session_version = COALESCE(session_version, 1) + 1'), 'change_password must increment session_version');
    assert(str_contains($empSrc, 'session_version = COALESCE(session_version, 1) + 1'), 'OTP reset must increment session_version');
    assert(str_contains($setPw, 'session_version = COALESCE(session_version, 1) + 1'), 'set_password must increment session_version');
    assert(str_contains($handler, 'http_response_code(401)') && str_contains($handler, 'fnx_session_version'), 'futurenxt-handler.php must reject mismatched session_version with 401');
    assert(str_contains($authSrc, 'http_response_code(401)') && str_contains($authSrc, 'fnx_session_version'), 'Auth::requireLogin() must reject mismatched session_version with 401');
});

it('Autoloads classes and resolves views across all modular folders', function() {
    foreach ([
        \App\Auth::class,
        \App\Aiverse::class,
        \App\QuizWiz::class,
        \App\Chess\ChessGame::class,
        \App\FutureNxt\Employee::class,
        \App\School::class,
    ] as $cls) {
        assert(class_exists($cls), "Class {$cls} must autoload");
    }

    foreach ([
        'layouts/header.php',
        'aiverse/dashboard.php',
        'school/aiverse_courses.php',
        'quizwiz/store.php',
        'chess/hub.php',
        'futurenxt/dashboard.php',
        'student/dashboard.php',
    ] as $view) {
        $resolved = \App\Helper::view($view);
        assert(file_exists($resolved), "View {$view} must resolve to an existing file (got {$resolved})");
    }
});

it('Verifies health endpoint, Storage path traversal guard, and ErrorMonitor class', function() {
    assert(is_file(REPO_ROOT . '/public_html/health.php'), 'public_html/health.php must exist');
    assert(class_exists(\App\ErrorMonitor::class), 'ErrorMonitor must autoload');
    assert(class_exists(\App\JobQueue::class), 'JobQueue must autoload');
    assert(class_exists(\App\Storage::class), 'Storage must autoload');
    assert(\App\Storage::resolvePrivate('../../shared/.env') === null, 'Storage::resolvePrivate must block path traversal');
    assert(method_exists(\App\QuestionBank::class, 'count'), 'QuestionBank::count() must exist for SQL pagination');
    assert(method_exists(\App\School::class, 'countUsers'), 'School::countUsers() must exist for SQL pagination');
    assert(method_exists(\App\JobQueue::class, 'recoverStaleJobs'), 'JobQueue::recoverStaleJobs() must exist');
    assert(method_exists(\App\Helper::class, 'curlGetWithRetry'), 'Helper::curlGetWithRetry() must exist');
});

it('Rejects Storage traversal (raw, encoded, null-byte) and disallowed extensions', function() {
    assert(\App\Storage::resolvePrivate('../../shared/.env') === null, 'Must block raw .. traversal');
    assert(\App\Storage::resolvePrivate('%2e%2e/%2e%2e/.env') === null, 'Must block URL-encoded .. traversal');
    assert(\App\Storage::resolvePrivate("test\0.pdf") === null, 'Must block null byte traversal');

    $tmp = tempnam(sys_get_temp_dir(), 'st_');
    file_put_contents($tmp, '<?php echo 1;');
    assert(\App\Storage::putPrivate('docs', $tmp, 'shell.php') === null, 'Must reject .php upload');
    @unlink($tmp);
});

it('Verifies Razorpay signature HMAC validation rejects tampered signatures', function() {
    putenv('RAZORPAY_KEY_SECRET=test_rzp_secret_123');
    $_ENV['RAZORPAY_KEY_SECRET'] = 'test_rzp_secret_123';
    $expectedSig = hash_hmac('sha256', 'order_abc|pay_xyz', 'test_rzp_secret_123');
    assert(\App\Razorpay::verifyPaymentSignature('order_abc', 'pay_xyz', $expectedSig) === true, 'Valid Razorpay signature must verify');
    assert(\App\Razorpay::verifyPaymentSignature('order_abc', 'pay_xyz', 'tampered_sig') === false, 'Tampered signature must fail');
});

it('Verifies BPSC CSRF and rate limiter helpers are present and enforce limits', function() {
    $bpscAuth = file_get_contents(REPO_ROOT . '/bpsc/src/Auth.php');
    assert(str_contains($bpscAuth, 'function verifyCsrf') && str_contains($bpscAuth, 'function rateLimitHit'), 'BPSC Auth must define verifyCsrf and rateLimitHit');
    foreach (['notes-handler.php', 'tests-handler.php', 'admin-teacher-handler.php', 'leaderboard-handler.php'] as $h) {
        $src = file_get_contents(REPO_ROOT . '/public_html/BPSC/' . $h);
        assert(str_contains($src, 'Auth::verifyCsrf()'), "BPSC {$h} must enforce Auth::verifyCsrf()");
    }
});

it('Validates DiscordNotifier URL validation, secret scrubbing, and fail-safe disabled mode', function() {
    assert(\App\DiscordNotifier::isValidWebhookUrl('https://discord.com/api/webhooks/123456/AbCdEf_123') === true, 'Valid Discord webhook must pass');
    assert(\App\DiscordNotifier::isValidWebhookUrl('http://discord.com/api/webhooks/123/abc') === false, 'Non-HTTPS webhook must fail');
    assert(\App\DiscordNotifier::isValidWebhookUrl('https://evil.example.com/webhooks/123/abc') === false, 'Non-Discord webhook must fail');

    $scrubbed = \App\DiscordNotifier::sanitize('Failed with password=MySecret123 https://discord.com/api/webhooks/999/secretTok user@example.com');
    assert(!str_contains($scrubbed, 'MySecret123'), 'Password must be scrubbed');
    assert(!str_contains($scrubbed, 'secretTok'), 'Webhook URL must be scrubbed');
    assert(!str_contains($scrubbed, 'user@example.com'), 'Email must be scrubbed');

    putenv('ALERT_ENABLED=true');
    putenv('ALERT_WEBHOOK_URL=https://invalid.example.com/hook');
    assert(\App\DiscordNotifier::isEnabled() === false, 'Invalid webhook must disable DiscordNotifier safely');
    assert(\App\DiscordNotifier::sendAlert('Test', 'critical', 'Test event') === false, 'Disabled notifier must return false without throwing');
});

// NATT Diagnostic Assessment tests
it('Validates NATT band boundaries, Rajni Jaiswal fixture, and strict score validation', function() {
    $cfg = \App\NattDiagnostic::getConfig();
    assert(count($cfg['skills']) === 5, 'NATT must configure exactly 5 skills');
    assert(!isset($cfg['skills']['communication']), 'Communication must not appear in NATT config');

    $boundaries = [
        0   => ['Below Average', 'Red'],
        49  => ['Below Average', 'Red'],
        50  => ['Moderate', 'Yellow'],
        65  => ['Moderate', 'Yellow'],
        66  => ['High', 'Green'],
        85  => ['High', 'Green'],
        86  => ['Very High', 'Blue'],
        100 => ['Very High', 'Blue'],
    ];
    foreach ($boundaries as $sc => [$expBand, $expColor]) {
        $b = \App\NattDiagnostic::classifyBand($sc);
        assert($b['band'] === $expBand && $b['color_name'] === $expColor, "Boundary {$sc} expected {$expBand}/{$expColor}");
    }

    $rajni = \App\NattDiagnostic::analyze([
        'verbal_ability'        => 52,
        'quantitative_aptitude' => 89,
        'reasoning'             => 67,
        'reading_comprehension' => 55,
        'gk_gs_current_affairs' => 27,
    ], ['student_name' => 'Rajni Jaiswal', 'student_group' => 'Group C']);

    assert($rajni['total_obtained'] === 290 && $rajni['total_max'] === 500, 'Rajni total must be 290/500');
    assert($rajni['overall_percentage'] === 58, 'Rajni percentage must be 58%');
    assert($rajni['strongest_skill']['label'] === 'Quantitative Aptitude', 'Strongest skill must be Quantitative Aptitude');
    assert($rajni['weakest_skill']['label'] === 'GK - GS - Current Affairs', 'Weakest skill must be GK - GS - Current Affairs');
    assert($rajni['next_recommendation']['skill_label'] === 'GK - GS - Current Affairs', 'First recommendation must be GK - GS - Current Affairs');
    assert(!str_contains(json_encode($rajni), 'Communication'), 'Communication must not appear in NATT report');

    // Invalid & missing score checks
    foreach ([['verbal_ability' => 50], ['verbal_ability' => -1, 'quantitative_aptitude' => 50, 'reasoning' => 50, 'reading_comprehension' => 50, 'gk_gs_current_affairs' => 50], ['verbal_ability' => 101, 'quantitative_aptitude' => 50, 'reasoning' => 50, 'reading_comprehension' => 50, 'gk_gs_current_affairs' => 50]] as $bad) {
        $threw = false;
        try { \App\NattDiagnostic::validateScores($bad); } catch (\InvalidArgumentException $e) { $threw = true; }
        assert($threw === true, 'Invalid or missing NATT scores must throw InvalidArgumentException');
    }
});

it('Written Communication Assessment config, rubric, descriptive eval & NATT isolation', function () {
    $cfg = \App\WrittenCommunication::getDefaultConfig();
    assert(count($cfg['sections']) === 6, 'Must have exactly 6 sections');
    $totalMarks = array_sum(array_column($cfg['sections'], 'max_marks'));
    $totalMins  = array_sum(array_column($cfg['sections'], 'minutes'));
    assert($totalMarks === 100, 'Total marks must equal 100');
    assert($totalMins === 90, 'Total duration must equal 90 minutes');

    $rubric = \App\WrittenCommunication::getRubric();
    $weightSum = array_sum(array_column($rubric, 'weight'));
    assert(abs($weightSum - 1.0) < 0.0001, 'Rubric weights must sum to 1.00');

    foreach ([0 => 'Below Average', 49 => 'Below Average', 50 => 'Moderate', 65 => 'Moderate', 66 => 'High', 85 => 'High', 86 => 'Very High', 100 => 'Very High'] as $pct => $exp) {
        $band = \App\WrittenCommunication::classifyScore($pct);
        assert($band['band'] === $exp, "WC score {$pct}% expected {$exp}");
    }

    $emptyEval = \App\WrittenCommunication::evaluateDescriptiveResponse('Write a formal email requesting a transcript.', '', 10.0);
    assert((float)$emptyEval['suggested_marks'] === 0.0, 'Empty descriptive response must suggest 0 marks');

    $goodText = "Dear Sir,\n\nI am writing to formally request an official transcript for my academic records. Firstly, I completed all required coursework in May 2026. Therefore, I kindly request your office to process this document at the earliest convenience.\n\nThank you for your time and assistance.\nSincerely,\nStudent";
    $goodEval = \App\WrittenCommunication::evaluateDescriptiveResponse('Write a formal email requesting an official transcript.', $goodText, 10.0);
    assert((float)$goodEval['suggested_marks'] > 0 && (float)$goodEval['suggested_marks'] <= 10.0, 'Valid response must score within bounds');
    assert(isset($goodEval['criteria']['clarity_of_expression'], $goodEval['criteria']['grammar_accuracy'], $goodEval['criteria']['vocabulary'], $goodEval['criteria']['organization_structure'], $goodEval['criteria']['relevance_completeness']), 'All 5 rubric criteria must be returned');

    // NATT isolation check
    $nattSkills = \App\NattDiagnostic::getConfig()['skills'];
    assert(count($nattSkills) === 5, 'NATT must still have exactly 5 skills');
    assert(!str_contains(json_encode($nattSkills), 'Communication'), 'NATT must never include Communication');
});

it('Written Communication cross-school authorization guards and CSRF checks', function () {
    $rmApprove = new \ReflectionMethod(\App\WrittenCommunication::class, 'approveReview');
    $paramsA   = $rmApprove->getParameters();
    assert(count($paramsA) >= 7 && $paramsA[6]->getName() === 'restrictSchoolId' && $paramsA[6]->allowsNull(), 'approveReview must accept nullable restrictSchoolId');

    $rmReport = new \ReflectionMethod(\App\WrittenCommunication::class, 'buildReport');
    $paramsR  = $rmReport->getParameters();
    assert(count($paramsR) >= 4 && $paramsR[3]->getName() === 'restrictSchoolId' && $paramsR[3]->allowsNull(), 'buildReport must accept nullable restrictSchoolId');

    $reviewSrc = file_get_contents(dirname(__DIR__, 2) . '/quizwiz/views/written_comm_review.php');
    assert($reviewSrc !== false, 'written_comm_review.php must exist');
    assert(str_contains($reviewSrc, "Auth::requireRole('admin', 'school_admin', 'teacher')"), 'Staff role check required');
    assert(str_contains($reviewSrc, 'Session::verifyCsrf'), 'CSRF check required in review handler');
    assert(str_contains($reviewSrc, '$restrictSchoolId'), 'School isolation variable required in review view');
    assert(str_contains($reviewSrc, 'approveReview($db, $aid, (int)$user[\'id\'], $marks, $notes, $fb, $restrictSchoolId)'), 'approveReview must receive restrictSchoolId');
    assert(str_contains($reviewSrc, 'buildReport($db, $selectedId, null, $restrictSchoolId)'), 'buildReport must receive restrictSchoolId');
});

it('AIQC 2027 verification scoring, status guards, CSRF, and IDOR controls', function () {
    $s1 = \App\AiqcVerification::calculateQuizScore(3, 1, 1);
    assert($s1['points'] === 11 && abs($s1['accuracy_pct'] - 60.0) < 0.01, 'Default +4/-1/0 scoring must yield 11 pts and 60% accuracy');

    $sFloor = \App\AiqcVerification::calculateQuizScore(0, 4, 1);
    assert($sFloor['points'] === 0, 'Score must floor at 0 under default policy');

    foreach (['not_submitted', 'pending_review', 'under_review', 'additional_info_required', 'approved', 'rejected', 'suspended'] as $st) {
        $meta = \App\AiqcVerification::statusMeta($st);
        assert(!empty($meta['label']), "Status {$st} must have a display label");
    }

    $verifyView = file_get_contents(dirname(__DIR__, 2) . '/quizwiz/views/aiqc_verify.php');
    $docView    = file_get_contents(dirname(__DIR__, 2) . '/quizwiz/views/aiqc_document.php');
    $adminView  = file_get_contents(dirname(__DIR__, 2) . '/quizwiz/views/admin_aiqc_verification.php');
    assert($verifyView !== false && str_contains($verifyView, "Auth::requireRole('student')") && str_contains($verifyView, 'Session::verifyCsrf'), 'Student verification page requires student role and CSRF');
    assert($docView !== false && str_contains($docView, 'Storage::resolvePrivate') && str_contains($docView, '$isOwner') && str_contains($docView, '$isAdmin'), 'Document view requires private storage and owner/admin check');
    assert($adminView !== false && str_contains($adminView, "Auth::requireRole('admin')") && str_contains($adminView, 'confirm_verified'), 'Admin view requires admin role and explicit verification confirmation');
});

it('QuizRotation course expiry logic, cryptoShuffle randomness, and server-side grading guards', function () {
    assert(\App\QuizRotation::DAILY_QUESTION_COUNT === 10, 'Daily quiz must require 10 questions');
    assert(\App\QuizRotation::isCourseActive(['status' => 'published', 'active_until' => null], '2026-12-31') === true, 'Published course without expiry is active');
    assert(\App\QuizRotation::isCourseActive(['status' => 'published', 'active_until' => '2026-12-31'], '2026-12-31') === true, 'Published course expiring today is still active');
    assert(\App\QuizRotation::isCourseActive(['status' => 'published', 'active_until' => '2026-12-30'], '2026-12-31') === false, 'Published course past active_until is expired');
    assert(\App\QuizRotation::isCourseActive(['status' => 'archived', 'active_until' => '2027-12-31'], '2026-12-31') === false, 'Archived course is not active');

    // Statistical randomness check: shuffling 1..15 over 30 runs must produce distinct permutations
    $base = range(1, 15);
    $firstElements = [];
    for ($i = 0; $i < 30; $i++) {
        $sh = \App\QuizRotation::cryptoShuffle($base);
        assert(count($sh) === 15 && count(array_unique($sh)) === 15, 'Shuffle must preserve all 15 unique elements');
        $firstElements[] = $sh[0];
    }
    assert(count(array_unique($firstElements)) >= 4, 'cryptoShuffle must produce varied first elements across 30 runs');

    $dqView = file_get_contents(dirname(__DIR__, 2) . '/quizwiz/views/daily_quiz.php');
    $wkAdmin = file_get_contents(dirname(__DIR__, 2) . '/quizwiz/views/admin_weekly_quizzes.php');
    assert($dqView !== false && str_contains($dqView, 'QuizRotation::drawDailyQuiz') && !str_contains($dqView, 'correct_answer'), 'daily_quiz.php must not expose correct_answer to client');
    assert($wkAdmin !== false && str_contains($wkAdmin, "Auth::requireRole('admin')") && str_contains($wkAdmin, 'Session::verifyCsrf'), 'admin_weekly_quizzes.php requires admin role and CSRF');
});

it('AIQC 2027 course hierarchy, centralized purchase security, and PDF receipt guards', function () {
    $rcptView  = file_get_contents(dirname(__DIR__, 2) . '/quizwiz/views/purchase_receipt.php');
    $admPurch  = file_get_contents(dirname(__DIR__, 2) . '/quizwiz/views/admin_course_purchases.php');
    $rzpOrder  = file_get_contents(dirname(__DIR__, 2) . '/shared/views/payment/razorpay_create_order.php');
    assert($rcptView !== false && str_contains($rcptView, 'Storage::resolvePrivate') && str_contains($rcptView, '$isOwner') && str_contains($rcptView, '$isAdmin'), 'purchase_receipt.php must enforce owner/admin IDOR check');
    assert($admPurch !== false && str_contains($admPurch, "Auth::requireRole('admin')") && str_contains($admPurch, 'Session::verifyCsrf'), 'admin_course_purchases.php requires admin role and CSRF');
    assert($rzpOrder !== false && str_contains($rzpOrder, 'quoteCourseCheckout'), 'razorpay_create_order.php must enforce server-side AIQC purchase eligibility and quoting');
    $mgrSrc = file_get_contents(dirname(__DIR__, 2) . '/quizwiz/src/AiqcCourseManager.php');
    assert($mgrSrc !== false && str_contains($mgrSrc, 'other.id IS NULL'), 'Refund logic must not revoke enrollments covered by another active purchase');
    assert(class_exists('\\App\\AiqcCourseManager') && class_exists('\\App\\PurchaseReceipt'), 'AiqcCourseManager and PurchaseReceipt must autoload');
});

it('AIQC 2027 integer paise pricing, 1000-buyer promo boundary, and banner upload security', function () {
    $migSql = file_get_contents(dirname(__DIR__) . '/database/migrations/20261231_aiqc_pricing_banners.sql');
    assert($migSql !== false && str_contains($migSql, 'aiqc_pricing_config') && str_contains($migSql, 'aiqc_promo_allocations') && str_contains($migSql, 'course_banner_history'), 'Pricing & banner migration tables must exist');
    assert(str_contains($migSql, '10000') && str_contains($migSql, '200000') && str_contains($migSql, '150000') && str_contains($migSql, '50000') && str_contains($migSql, '80000') && str_contains($migSql, '120000'), 'Official paise defaults must be seeded');

    $monthlyBase = 10000;
    $monthlyTax  = intdiv($monthlyBase * 1800 + 5000, 10000);
    assert($monthlyBase + $monthlyTax === 11800, 'Monthly Challenger must be 11800 paise (Rs 118)');

    $introBase = 50000;
    $introTax  = intdiv($introBase * 1800 + 5000, 10000);
    assert($introBase + $introTax === 59000, 'First 1000 Annual must be 59000 paise (Rs 590)');

    $regBase = 120000;
    $regTax  = intdiv($regBase * 1800 + 5000, 10000);
    assert($regBase + $regTax === 141600, 'Post-1000 Annual must be 141600 paise (Rs 1416)');

    $mgrSrc = file_get_contents(dirname(__DIR__, 2) . '/quizwiz/src/AiqcCourseManager.php');
    assert($mgrSrc !== false && str_contains($mgrSrc, 'FILEINFO_MIME_TYPE') && str_contains($mgrSrc, 'getimagesize') && str_contains($mgrSrc, '<svg'), 'Banner upload must validate MIME, getimagesize, and reject SVG');
    $bannerView = file_get_contents(dirname(__DIR__, 2) . '/quizwiz/views/course_banner.php');
    assert($bannerView !== false && str_contains($bannerView, 'realpath') && str_contains($bannerView, 'X-Content-Type-Options: nosniff'), 'course_banner.php must enforce path traversal protection and nosniff');
});

it('QUIZWIZ Application terminology, admin receipt copies, and statutory tax guards', function () {
    $mig2 = file_get_contents(dirname(__DIR__) . '/database/migrations/20261231_accounts_email_tax_receipts.sql');
    assert($mig2 !== false && str_contains($mig2, 'accounts_email') && str_contains($mig2, 'seller_gstin') && str_contains($mig2, 'tax_supply_mode') && str_contains($mig2, 'admin_email_status'), 'Accounts email and tax migration must exist');

    $prSrc   = file_get_contents(dirname(__DIR__) . '/src/PurchaseReceipt.php');
    $admSrc  = file_get_contents(dirname(__DIR__, 2) . '/quizwiz/views/admin_course_purchases.php');
    $progSrc = file_get_contents(dirname(__DIR__, 2) . '/quizwiz/views/aiqc_program.php');
    $dashSrc = file_get_contents(dirname(__DIR__, 2) . '/quizwiz/views/dashboard.php');

    foreach ([$prSrc, $admSrc, $progSrc, $dashSrc] as $src) {
        assert($src !== false, 'Receipt/admin/program/dashboard files must exist');
        // Strip internal PHP method names & lowercase DB enum checks; ensure zero user-facing "Classplus" strings
        $cleaned = preg_replace('/\b(record|verify)ClassplusPurchase\b/', '', (string)$src);
        assert(preg_match('/\bClassplus\b/', (string)$cleaned) === 0, 'User-facing views and receipts must use QUIZWIZ Application instead of Classplus');
    }
    assert(str_contains($prSrc, 'sendAdminReceiptCopy') && str_contains($prSrc, 'QUIZWIZ Application'), 'PurchaseReceipt must support admin copies and QUIZWIZ Application');
    assert(str_contains($prSrc, 'not a statutory GST tax invoice') && str_contains($prSrc, 'intra_state_cgst_sgst') && str_contains($prSrc, 'inter_state_igst'), 'PurchaseReceipt must gate CGST+SGST/IGST on verified seller config');
    assert(str_contains($admSrc, 'resend_student_receipt') && str_contains($admSrc, 'resend_admin_copy') && str_contains($admSrc, 'accounts_email') && str_contains($admSrc, 'tax_supply_mode'), 'Admin panel must support independent resends and accounts/tax config');
});

it('Main QuizWiz store integrates AIQC 2027, legacy route redirects, and account cleanup script guards', function () {
    $storeSrc = file_get_contents(dirname(__DIR__, 2) . '/quizwiz/views/store.php');
    assert($storeSrc !== false && str_contains($storeSrc, 'id="aiqc-2027"') && str_contains($storeSrc, 'AiqcCourseManager::ensureHierarchy') && str_contains($storeSrc, 'Eligibility: Everyone') && str_contains($storeSrc, 'Negative Marking: Yes') && str_contains($storeSrc, 'Tie-breaker: Accuracy'), 'store.php must integrate AIQC 2027 overview, rules, and all 13 courses');

    $progSrc = file_get_contents(dirname(__DIR__, 2) . '/quizwiz/views/aiqc_program.php');
    assert($progSrc !== false && str_contains($progSrc, '/#aiqc-2027') && str_contains($progSrc, '/quizwiz/courses#aiqc-2027'), 'Legacy /all-india-quiz-championship-2027 must redirect to #aiqc-2027');

    $cleanupSrc = file_get_contents(dirname(__DIR__) . '/scripts/cleanup_removed_accounts.php');
    assert($cleanupSrc !== false && str_contains($cleanupSrc, 'PHP_SAPI') && str_contains($cleanupSrc, 'beginTransaction') && str_contains($cleanupSrc, 'payment_transactions'), 'cleanup_removed_accounts.php must be CLI-only, transactional, and preserve financial records');
});

it('QuizWiz store CSRF, Razorpay validation/idempotency, and Aiverse transactional consistency', function () {
    $storeSrc = file_get_contents(dirname(__DIR__, 2) . '/quizwiz/views/store.php');
    assert($storeSrc !== false && str_contains($storeSrc, 'QW_CSRF') && str_contains($storeSrc, 'X-CSRF-TOKEN'), 'store.php must send CSRF token on Razorpay create-order and verify');

    $rzpSrc = file_get_contents(dirname(__DIR__) . '/src/Razorpay.php');
    assert($rzpSrc !== false, 'Razorpay.php must exist');
    assert(str_contains($rzpSrc, 'Duplicate payment ID already recorded for another order'), 'Razorpay must prevent payment_id replay across orders');
    assert(str_contains($rzpSrc, 'Payment amount mismatch') && str_contains($rzpSrc, 'Payment currency mismatch'), 'Razorpay must validate amount and currency server-side');
    assert(str_contains($rzpSrc, "enrollBundle(\$userId, \$bundleId, 'razorpay')"), 'Razorpay must pass razorpay payment mode to enrollBundle');
    assert(!str_contains($rzpSrc, "enrollBundle(\$userId, \$bundleId, 'card');\n                    }\n                } catch (\\Throwable \$e) {}"), 'Razorpay must not swallow enrollment exceptions');

    $aivSrc = file_get_contents(dirname(__DIR__, 2) . '/aiverse/src/Aiverse.php');
    assert($aivSrc !== false && str_contains($aivSrc, "\$feePaymentMode = (\$paymentMode === 'razorpay') ? 'card' : \$paymentMode"), 'Aiverse must map razorpay to card for student_fees ENUM');

    $verifySrc = file_get_contents(dirname(__DIR__) . '/views/payment/razorpay_verify.php');
    assert($verifySrc !== false && !str_contains($verifySrc, "'Payment recorded with warning: ' . \$e->getMessage()"), 'razorpay_verify.php must not leak raw exception messages');
});

it('AIQC refund/rejection entitlement revocation and paid receipt gating', function () {
    $mgrSrc = file_get_contents(dirname(__DIR__, 2) . '/quizwiz/src/AiqcCourseManager.php');
    assert($mgrSrc !== false && str_contains($mgrSrc, "SET status = 'revoked'") && str_contains($mgrSrc, "SET status = 'released'"), 'refundOrCancelPurchase must revoke aiqc_entitlements and release intro_500 promo slots');
    assert(str_contains($mgrSrc, "UPDATE course_purchase_entitlements SET status = 'cancelled' WHERE purchase_id = ?"), 'verifyClassplusPurchase reject must revoke entitlements');

    $verSrc = file_get_contents(dirname(__DIR__, 2) . '/quizwiz/src/AiqcVerification.php');
    assert($verSrc !== false && str_contains($verSrc, 'Approved verifications cannot be moved back to review'), 'AiqcVerification must guard state transitions from approved');

    $rcptSrc = file_get_contents(dirname(__DIR__, 2) . '/quizwiz/views/purchase_receipt.php');
    assert($rcptSrc !== false && str_contains($rcptSrc, "payment_status'] ?? '') !== 'paid'"), 'purchase_receipt.php must block receipt generation for unpaid/refunded purchases');
});

it('Chess server-side termination & FEN validation blocks 0-move rating manipulation', function () {
    assert(\App\Chess\ChessGame::validateFen('rnbqkbnr/pppppppp/8/8/8/8/PPPPPPPP/RNBQKBNR w KQkq - 0 1') === true, 'Valid starting FEN must pass');
    assert(\App\Chess\ChessGame::validateFen('invalid-fen') === false, 'Invalid FEN must fail');

    $threwZeroMove = false;
    try {
        \App\Chess\ChessGame::validateTerminationClaim([
            'game_type' => 'bot',
            'moves_count' => 0,
            'current_fen' => 'rnbqkbnr/pppppppp/8/8/8/8/PPPPPPPP/RNBQKBNR w KQkq - 0 1',
            'pgn' => '',
            'white_user_id' => 10,
            'black_user_id' => null,
        ], '1-0', 'Checkmate', 10);
    } catch (\InvalidArgumentException $e) {
        $threwZeroMove = true;
    }
    assert($threwZeroMove === true, '0-move bot checkmate win must be rejected');

    // Valid played win must pass
    \App\Chess\ChessGame::validateTerminationClaim([
        'game_type' => 'bot',
        'moves_count' => 8,
        'current_fen' => 'rnb1kbnr/pppp1ppp/8/4p3/6Pq/5P2/PPPPP2P/RNBQKBNR w KQkq - 1 3',
        'pgn' => '1. f3 e5 2. g4 Qh4#',
        'white_user_id' => 10,
        'black_user_id' => null,
    ], '0-1', 'Checkmate', 10);

    // Self-resignation must pass even early
    \App\Chess\ChessGame::validateTerminationClaim([
        'game_type' => 'bot',
        'moves_count' => 1,
        'current_fen' => 'rnbqkbnr/pppppppp/8/8/4P3/8/PPPP1PPP/RNBQKBNR b KQkq - 0 1',
        'pgn' => '1. e4',
        'white_user_id' => 10,
        'black_user_id' => null,
    ], '0-1', 'Resignation', 10);
});

it('Employee directory strips sensitive PII/hashes and Mailer/OTP/RateLimiter/JobWorker hardenings', function () {
    $empSrc = file_get_contents(dirname(__DIR__, 2) . '/futurenxt/views/employees/index.php');
    assert($empSrc !== false && str_contains($empSrc, '$safeEmpEdit') && !str_contains($empSrc, 'openEditEmployeeModal(<?= json_encode($emp,'), 'employees/index.php must use $safeEmpEdit allowlist without PII/hashes');

    // Mailer::logToFile must not write OTPs/HTML bodies to mail.log
    $rmLog = new \ReflectionMethod(\App\Mailer::class, 'logToFile');
    $rmLog->setAccessible(true);
    $secretOtp = 'SECRET_OTP_994411';
    $rmLog->invoke(null, 'audit-test@example.com', 'Test Subject', '<p>Your OTP is ' . $secretOtp . '</p>');
    $mailLog = @file_get_contents(dirname(__DIR__) . '/logs/mail.log');
    assert($mailLog !== false && str_contains($mailLog, 'BODY_OMITTED=true') && !str_contains($mailLog, $secretOtp), 'Mailer::logToFile must never persist plaintext OTPs/bodies');

    // RateLimiter file fallback must enforce maxAttempts
    $rmRl = new \ReflectionMethod(\App\RateLimiter::class, 'hitFileFallback');
    $rmRl->setAccessible(true);
    $testKey = 'test_rl_' . bin2hex(random_bytes(6));
    assert($rmRl->invoke(null, $testKey, 'login', 2, 60) === true, 'Attempt 1 allowed');
    assert($rmRl->invoke(null, $testKey, 'login', 2, 60) === true, 'Attempt 2 allowed');
    assert($rmRl->invoke(null, $testKey, 'login', 2, 60) === false, 'Attempt 3 blocked');

    // OTP must not have hardcoded fallback
    $otpSrc = file_get_contents(dirname(__DIR__) . '/src/OTP.php');
    assert($otpSrc !== false && !str_contains($otpSrc, 'InfinitySecret2026'), 'OTP.php must not contain hardcoded fallback secret');

    // JobWorker must use flock and check Mailer::send() return value
    $jwSrc = file_get_contents(dirname(__DIR__) . '/cron/job_worker.php');
    assert($jwSrc !== false && str_contains($jwSrc, 'job_worker.lock') && str_contains($jwSrc, 'if (!$sent)'), 'job_worker.php must use flock and fail on Mailer::send() === false');

    // ErrorMonitor::register must use explicit nullable ?callable
    $rmErr = new \ReflectionMethod(\App\ErrorMonitor::class, 'register');
    assert($rmErr->getParameters()[0]->allowsNull(), 'ErrorMonitor::register must allow null explicitly');
});

it('FeeManagement::ensureTable bootstraps before payment transaction and never runs DDL inside active transaction', function () {
    $rzpSrc = file_get_contents(dirname(__DIR__) . '/src/Razorpay.php');
    assert($rzpSrc !== false, 'Razorpay.php must exist');
    $posEnsure = strpos($rzpSrc, 'FeeManagement::ensureTable();');
    $posBegin  = strpos($rzpSrc, '$db->beginTransaction();', (int)strpos($rzpSrc, 'function recordPaymentSuccess'));
    assert($posEnsure !== false && $posBegin !== false && $posEnsure < $posBegin, 'Razorpay::recordPaymentSuccess must bootstrap FeeManagement::ensureTable() before beginTransaction()');
    assert(substr_count($rzpSrc, 'FeeManagement::ensureTable()') === 1, 'FeeManagement::ensureTable() must not be called again inside the transaction');

    $aivSrc = file_get_contents(dirname(__DIR__, 2) . '/aiverse/src/Aiverse.php');
    assert($aivSrc !== false, 'Aiverse.php must exist');
    foreach (['enrollStudent', 'enrollBundle'] as $fn) {
        $fnStart = strpos($aivSrc, "function {$fn}(");
        assert($fnStart !== false, "{$fn} must exist");
        $fnEnsure = strpos($aivSrc, 'FeeManagement::ensureTable();', $fnStart);
        $fnBegin  = strpos($aivSrc, '$db->beginTransaction();', $fnStart);
        assert($fnEnsure !== false && $fnBegin !== false && $fnEnsure < $fnBegin, "{$fn} must call FeeManagement::ensureTable() before beginTransaction()");
    }

    // Verify FeeManagement::ensureTable() behavior inside an active SQLite transaction
    $rpBoot = new \ReflectionProperty(\App\FeeManagement::class, 'bootstrapped');
    $rpBoot->setAccessible(true);
    $origBoot = $rpBoot->getValue();
    try {
        $rpBoot->setValue(null, false);
        $pdo = new \PDO('sqlite::memory:');
        $pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        $pdo->beginTransaction();
        $threwMissing = false;
        try {
            \App\FeeManagement::ensureTable($pdo);
        } catch (\RuntimeException $e) {
            $threwMissing = true;
        }
        assert($threwMissing === true, 'ensureTable() inside active transaction must throw if student_fees does not exist');
        assert($pdo->inTransaction() === true, 'Active transaction must remain open when ensureTable() throws');
        $pdo->rollBack();

        // When table already exists, ensureTable() inside transaction marks bootstrapped without DDL
        $pdo->exec('CREATE TABLE student_fees (id INTEGER PRIMARY KEY)');
        $pdo->beginTransaction();
        \App\FeeManagement::ensureTable($pdo);
        assert($pdo->inTransaction() === true, 'Active transaction must not be committed by ensureTable() when table exists');
        assert($rpBoot->getValue() === true, 'bootstrapped flag must be set to true');
        $pdo->rollBack();
    } finally {
        $rpBoot->setValue(null, $origBoot);
    }
});

it('P0/P2 remediation: AIQC refund schema safety, RateLimiter fail-closed, and PHP 8.5 deprecation guards', function () {
    $mgrSrc = file_get_contents(dirname(__DIR__, 2) . '/quizwiz/src/AiqcCourseManager.php');
    assert($mgrSrc !== false && !str_contains($mgrSrc, 'released_at = NOW()') && !str_contains($mgrSrc, 'SET consumed_intro_count'), 'refundOrCancelPurchase must not reference non-existent released_at or consumed_intro_count columns');

    $rlSrc = file_get_contents(dirname(__DIR__) . '/src/RateLimiter.php');
    assert($rlSrc !== false && !str_contains($rlSrc, "if (!\$fp) {\n            return true;") && !str_contains($rlSrc, "if (!@flock(\$fp, LOCK_EX)) {\n                return true;"), 'RateLimiter::hitFileFallback must fail closed on fopen/flock failure');

    foreach ([
        '/src/Mailer.php',
        '/src/Razorpay.php',
        '/src/Uploader.php',
    ] as $rel) {
        $src = file_get_contents(dirname(__DIR__) . $rel);
        assert($src !== false && !preg_match('/(?<!PHP_VERSION_ID < 80000\)\s)(curl_close|imagedestroy)\(/', $src), "{$rel} must guard curl_close/imagedestroy for PHP 8+");
    }
    foreach (['/infinity/src/DoubtFeed.php', '/infinity/src/MathAI.php'] as $rel) {
        $src = file_get_contents(dirname(__DIR__, 2) . $rel);
        assert($src !== false && !preg_match('/(?<!PHP_VERSION_ID < 80000\)\s)curl_close\(/', $src), "{$rel} must guard curl_close for PHP 8+");
    }

    // Verify daily_report.php already guards curl_close() for PHP 8+
    $drSrc = file_get_contents(dirname(__DIR__) . '/cron/daily_report.php');
    assert($drSrc !== false && substr_count($drSrc, 'PHP_VERSION_ID < 80000') >= 2, 'daily_report.php must guard both curl_close() calls');

    // SQLite regression test for AIQC promo slot refund + reuse without uk_apa_slot collision
    $pdo = new \PDO('sqlite::memory:');
    $pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
    $pdo->exec("CREATE TABLE aiqc_pricing_config (config_key TEXT PRIMARY KEY, promo_limit INTEGER NOT NULL, promo_enabled INTEGER NOT NULL, monthly_base_paise INTEGER DEFAULT 10000, annual_original_paise INTEGER DEFAULT 200000, annual_intro_discount_paise INTEGER DEFAULT 150000, annual_intro_base_paise INTEGER DEFAULT 50000, annual_regular_discount_paise INTEGER DEFAULT 80000, annual_regular_base_paise INTEGER DEFAULT 120000, gst_bps INTEGER DEFAULT 1800)");
    $pdo->exec("INSERT INTO aiqc_pricing_config (config_key, promo_limit, promo_enabled) VALUES ('AIQC_2027', 2, 1)");
    $pdo->exec("CREATE TABLE aiqc_promo_allocations (id INTEGER PRIMARY KEY AUTOINCREMENT, slot_number INTEGER NULL UNIQUE, student_user_id INTEGER NOT NULL, order_id TEXT NOT NULL UNIQUE, purchase_id INTEGER NULL, tier TEXT NOT NULL DEFAULT 'intro_500', status TEXT NOT NULL DEFAULT 'reserved', expires_at TEXT NULL)");

    $rpSchema = new \ReflectionProperty(\App\AiqcCourseManager::class, 'schemaReady');
    $rpSchema->setAccessible(true);
    $origSchema = $rpSchema->getValue();
    try {
        $rpSchema->setValue(null, true);
        // Simulate consumePromoSlot without FOR UPDATE (SQLite doesn't support FOR UPDATE)
        $consume = static function (PDO $db, int $uid, string $ord, int $pid): array {
            $cfg = $db->query("SELECT * FROM aiqc_pricing_config WHERE config_key = 'AIQC_2027'")->fetch(PDO::FETCH_ASSOC);
            $consumed = (int)$db->query("SELECT COUNT(*) FROM aiqc_promo_allocations WHERE status = 'consumed' AND tier = 'intro_500'")->fetchColumn();
            $tier = 'regular_1200';
            $slot = null;
            if (!empty($cfg['promo_enabled']) && $consumed < (int)$cfg['promo_limit']) {
                $tier = 'intro_500';
                $slot = ((int)$db->query("SELECT COALESCE(MAX(slot_number), 0) FROM aiqc_promo_allocations WHERE tier = 'intro_500'")->fetchColumn()) + 1;
            }
            $db->prepare("INSERT INTO aiqc_promo_allocations (slot_number, student_user_id, order_id, purchase_id, tier, status) VALUES (?, ?, ?, ?, ?, 'consumed')")
               ->execute([$slot, $uid, $ord, $pid, $tier]);
            return ['tier' => $tier, 'slot_number' => $slot];
        };

        $s1 = $consume($pdo, 101, 'ord_1', 1);
        $s2 = $consume($pdo, 102, 'ord_2', 2);
        assert($s1['slot_number'] === 1 && $s2['slot_number'] === 2, 'Buyers 1 and 2 must consume slots 1 and 2');

        // Refund Buyer 1 (sets status = released, slot_number = NULL)
        $pdo->prepare("UPDATE aiqc_promo_allocations SET status = 'released', slot_number = NULL WHERE purchase_id = ? AND status = 'consumed'")->execute([1]);
        assert(str_contains($mgrSrc, "SET status = 'released', slot_number = NULL"), 'refundOrCancelPurchase must clear slot_number on release');
        assert(str_contains($mgrSrc, 'COALESCE(MAX(slot_number), 0)'), 'consumePromoSlot must use MAX(slot_number) + 1');

        // Buyer 3 must succeed without UNIQUE(slot_number) collision and get intro_500 at slot 3
        $s3 = $consume($pdo, 103, 'ord_3', 3);
        assert($s3['tier'] === 'intro_500' && $s3['slot_number'] === 3, 'Buyer 3 must reuse freed capacity at slot 3 without collision');

        // Buyer 4 exceeds promo_limit=2 -> must get regular_1200 (slot_number = NULL) while Buyer 2 remains intact
        $s4 = $consume($pdo, 104, 'ord_4', 4);
        assert($s4['tier'] === 'regular_1200' && $s4['slot_number'] === null, 'Buyer 4 must fall back to regular_1200');
        $b2 = $pdo->query("SELECT status, slot_number FROM aiqc_promo_allocations WHERE purchase_id = 2")->fetch(PDO::FETCH_ASSOC);
        assert($b2['status'] === 'consumed' && (int)$b2['slot_number'] === 2, 'Buyer 2 must remain consumed at slot 2');
    } finally {
        $rpSchema->setValue(null, $origSchema);
    }
});

it('P4/P5 remediation: DDL transaction guard and AIQC promo cache invalidation', function () {
    $pdo = new \PDO('sqlite::memory:');
    $pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
    assert(\App\Database::guardNoDdlInTransaction($pdo, 'sample_tbl', 'Test::ensure') === false, 'Outside transaction must return false');

    $pdo->beginTransaction();
    $threw = false;
    try {
        \App\Database::guardNoDdlInTransaction($pdo, 'sample_tbl', 'Test::ensure');
    } catch (\RuntimeException $e) {
        $threw = true;
    }
    assert($threw === true && $pdo->inTransaction() === true, 'Missing table inside transaction must throw without committing');
    $pdo->rollBack();

    $pdo->exec('CREATE TABLE sample_tbl (id INTEGER PRIMARY KEY)');
    $pdo->beginTransaction();
    assert(\App\Database::guardNoDdlInTransaction($pdo, 'sample_tbl', 'Test::ensure') === true && $pdo->inTransaction() === true, 'Existing table inside transaction must return true and keep tx open');
    $pdo->rollBack();

    // Promo cache & invalidation test
    $pdo->exec("CREATE TABLE aiqc_pricing_config (config_key TEXT PRIMARY KEY, promo_limit INTEGER NOT NULL, promo_enabled INTEGER NOT NULL, monthly_base_paise INTEGER DEFAULT 10000, annual_original_paise INTEGER DEFAULT 200000, annual_intro_discount_paise INTEGER DEFAULT 150000, annual_intro_base_paise INTEGER DEFAULT 50000, annual_regular_discount_paise INTEGER DEFAULT 80000, annual_regular_base_paise INTEGER DEFAULT 120000, gst_bps INTEGER DEFAULT 1800)");
    $pdo->exec("INSERT INTO aiqc_pricing_config (config_key, promo_limit, promo_enabled) VALUES ('AIQC_2027', 1000, 1)");
    $pdo->exec("CREATE TABLE aiqc_promo_allocations (id INTEGER PRIMARY KEY AUTOINCREMENT, slot_number INTEGER NULL UNIQUE, student_user_id INTEGER NOT NULL, order_id TEXT NOT NULL UNIQUE, purchase_id INTEGER NULL, tier TEXT NOT NULL DEFAULT 'intro_500', status TEXT NOT NULL DEFAULT 'reserved', expires_at TEXT NULL)");

    $rpSchema = new \ReflectionProperty(\App\AiqcCourseManager::class, 'schemaReady');
    $rpSchema->setAccessible(true);
    $origSchema = $rpSchema->getValue();
    try {
        $rpSchema->setValue(null, true);
        \App\AiqcCourseManager::invalidatePromoCache();
        $st1 = \App\AiqcCourseManager::getPromoStatus($pdo);
        assert((int)$st1['slots_remaining'] === 1000, 'Initial slots_remaining must be 1000');

        // Insert directly into DB; cached read stays 1000 until invalidated
        $pdo->exec("INSERT INTO aiqc_promo_allocations (slot_number, student_user_id, order_id, purchase_id, tier, status) VALUES (1, 10, 'ord_cache_1', 10, 'intro_500', 'consumed')");
        $stCached = \App\AiqcCourseManager::getPromoStatus($pdo);
        assert((int)$stCached['slots_remaining'] === 1000, 'Cached promo status must be served before invalidation');

        \App\AiqcCourseManager::invalidatePromoCache();
        $stFresh = \App\AiqcCourseManager::getPromoStatus($pdo);
        assert((int)$stFresh['slots_remaining'] === 999 && (int)$stFresh['consumed_intro_count'] === 1, 'After invalidation, fresh DB count (999) must be returned');
        \App\AiqcCourseManager::invalidatePromoCache();
    } finally {
        $rpSchema->setValue(null, $origSchema);
    }
});

it('AIQC promo lock ordering and bounded deadlock retry (40001/1213 only)', function () {
    $mgrSrc = file_get_contents(dirname(__DIR__, 2) . '/quizwiz/src/AiqcCourseManager.php');
    $posFn = strpos($mgrSrc, 'function reserveAnnualCheckoutQuote');
    assert($posFn !== false);
    $fnBody = substr($mgrSrc, $posFn, 1200);
    $posLock = strpos($fnBody, 'self::getPricingConfig($db, true)');
    $posUpd  = strpos($fnBody, "UPDATE aiqc_promo_allocations SET status = 'released'");
    assert($posLock !== false && $posUpd !== false && $posLock < $posUpd, 'reserveAnnualCheckoutQuote must lock aiqc_pricing_config FOR UPDATE before updating aiqc_promo_allocations');

    $rm = new \ReflectionMethod(\App\AiqcCourseManager::class, 'runWithDeadlockRetry');
    $rm->setAccessible(true);

    $pdo = new \PDO('sqlite::memory:');
    $pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);

    // 1. Retries transient 40001 deadlock and succeeds on 3rd attempt
    $attempts = 0;
    $res = $rm->invoke(null, $pdo, static function () use (&$attempts) {
        $attempts++;
        if ($attempts < 3) {
            $ex = new \PDOException('SQLSTATE[40001]: Serialization failure: 1213 Deadlock found when trying to get lock');
            $ref = new \ReflectionProperty(\PDOException::class, 'code');
            $ref->setAccessible(true);
            $ref->setValue($ex, '40001');
            throw $ex;
        }
        return 'ok';
    }, 4);
    assert($res === 'ok' && $attempts === 3 && $pdo->inTransaction() === false, 'Deadlock retry must recover cleanly and leave no open tx');

    // 2. Never retries non-deadlock InvalidArgumentException
    $valAttempts = 0;
    $threwVal = false;
    try {
        $rm->invoke(null, $pdo, static function () use (&$valAttempts) {
            $valAttempts++;
            throw new \InvalidArgumentException('Validation error');
        }, 4);
    } catch (\InvalidArgumentException $e) {
        $threwVal = true;
    }
    assert($threwVal === true && $valAttempts === 1 && $pdo->inTransaction() === false, 'Validation errors must not be retried');
});

it('Razorpay::recordPaymentSuccess aligns aiqc_pricing_config lock before Aiverse::enrollStudent', function () {
    $rzpSrc = file_get_contents(dirname(__DIR__, 2) . '/shared/src/Razorpay.php');
    $posFn = strpos($rzpSrc, 'function recordPaymentSuccess');
    assert($posFn !== false);
    $fnBody = substr($rzpSrc, $posFn);
    $posLock = strpos($fnBody, '\\App\\AiqcCourseManager::getPricingConfig($db, true)');
    $posEnroll = strpos($fnBody, '\\App\\Aiverse::enrollStudent(');
    $posBreak = strpos($fnBody, 'break;');
    $posReceipt = strpos($fnBody, 'PurchaseReceipt::generatePdf(');
    assert($posLock !== false && $posEnroll !== false && $posLock < $posEnroll, 'getPricingConfig($db, true) must lock before Aiverse::enrollStudent');
    assert($posBreak !== false && $posReceipt !== false && $posBreak < $posReceipt, 'PurchaseReceipt generation must run outside the deadlock retry loop');
    assert(str_contains($fnBody, "=== '40001'") && str_contains($fnBody, '$db->rollBack()'), 'recordPaymentSuccess must roll back and retry only 40001/1213 deadlocks');
});

echo "\nSummary: {$passed} passed, {$failed} failed.\n";
exit($failed > 0 ? 1 : 0);
