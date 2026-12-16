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
    $otp = OTP::generate(6);
    assert(strlen($otp) === 6 && ctype_digit($otp), 'OTP is not a 6-digit number');
    $hash = OTP::hash($otp);
    assert(str_starts_with($hash, 'sha256:'), 'OTP hash must use sha256 prefix');
    assert(OTP::verify($otp, $hash) === true, 'Valid OTP failed verification');
    assert(OTP::verify('000000', $hash) === false, 'Incorrect OTP passed verification');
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

echo "\nSummary: {$passed} passed, {$failed} failed.\n";
exit($failed > 0 ? 1 : 0);
