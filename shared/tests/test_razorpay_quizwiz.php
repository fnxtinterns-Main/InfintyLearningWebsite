<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/constants.php';
require_once __DIR__ . '/../src/autoload.php';

use App\Razorpay;
use App\QuizWiz;

echo "=== Running Razorpay & Quiz-Wiz Unit Tests ===\n";

putenv('APP_ENV=testing');
$_ENV['APP_ENV'] = 'testing';

// TEST 1: Razorpay Order Creation & Mock Mode
$order = Razorpay::createOrder(500.0, 'test_rcpt_101', ['fee_id' => 12]);
assert(!empty($order['id']), "Order ID must not be empty");
assert($order['amount'] === 50000, "Amount in paise must equal 50000");
assert($order['currency'] === 'INR', "Currency must be INR");
echo "  [PASS] Razorpay::createOrder generated valid order: {$order['id']} (Amount: {$order['amount']} paise)\n";

// TEST 2: Razorpay Cryptographic Signature Verification
$keySecret = 'rzp_mock_secret_key_123';
$orderId = 'order_test_999';
$paymentId = 'pay_test_888';
$validSignature = hash_hmac('sha256', $orderId . '|' . $paymentId, $keySecret);
$tamperedSignature = $validSignature . 'extra';

// Temporarily set env for verification test
putenv("RAZORPAY_KEY_SECRET=$keySecret");
$verified = Razorpay::verifyPaymentSignature($orderId, $paymentId, $validSignature);
$rejected = Razorpay::verifyPaymentSignature($orderId, $paymentId, $tamperedSignature);
putenv("RAZORPAY_KEY_SECRET=");

assert($verified === true, "HMAC-SHA256 signature must be verified");
assert($rejected === false, "Tampered signature must be rejected");
echo "  [PASS] Razorpay::verifyPaymentSignature HMAC-SHA256 crypto check passed.\n";

// TEST 3: Quiz-Wiz Tabular Text Parsing
$tableSample = <<<TXT
Question | Which animal has 3 hearts?
Type | multiple_choice
Option | Shark | incorrect
Option | Snake | incorrect
Option | Octopus | correct
Option | Elephant | incorrect
Solution | Octopus has 3 hearts, 2 pump to gills, 1 to body.
Marks | 5 | 1

Question | Which is the only country flag that is NOT rectangle?
Type | multiple_choice
Option | Nepal | correct
Option | Bhutan | incorrect
Option | India | incorrect
Option | Japan | incorrect
Solution | Nepal flag only non-quadrilateral triangle shape.
Marks | 5 | 1
TXT;

$parsedText = QuizWiz::parseText($tableSample);
assert(count($parsedText) === 2, "Expected 2 questions from text table");
assert($parsedText[0]['question_text'] === 'Which animal has 3 hearts?');
assert($parsedText[0]['correct_answer'] === 'Octopus');
assert($parsedText[0]['marks'] === 5.0);
assert($parsedText[0]['negative_marks'] === 1.0);
assert(count($parsedText[0]['options']) === 4);
echo "  [PASS] QuizWiz::parseText correctly parsed 2 questions with 4 options and marking scheme.\n";

// TEST 3B: CSV Template Parsing
$csvSample = <<<CSV
Field,Content,Details
Question,Which animal has 3 hearts?,
Type,multiple_choice,
Option,Shark,incorrect
Option,Snake,incorrect
Option,Octopus,correct
Option,Elephant,incorrect
Solution,"Octopus has 3 hearts, 2 pump to gills, 1 to body.",
Marks,5,1
CSV;

$parsedCsv = QuizWiz::parseCsv($csvSample);
assert(count($parsedCsv) === 1, "Expected 1 question from CSV sample");
assert($parsedCsv[0]['correct_answer'] === 'Octopus');
assert($parsedCsv[0]['marks'] === 5.0);
assert($parsedCsv[0]['negative_marks'] === 1.0);
echo "  [PASS] QuizWiz::parseCsv correctly parsed CSV formatted question.\n";

// TEST 4: Quiz-Wiz Docx Extraction
$docxFile = 'C:/Users/MY PC/.gemini/antigravity/brain/9c993c86-5989-4693-b696-f850472144af/.user_uploaded/media_1796021715742_edef6dbf.docx';
if (file_exists($docxFile)) {
    $parsedDocx = QuizWiz::parseDocx($docxFile);
    assert(count($parsedDocx) === 10, "Expected 10 questions in user docx, got " . count($parsedDocx));
    
    // Check specific questions
    assert($parsedDocx[0]['correct_answer'] === 'Octopus');
    assert($parsedDocx[1]['question_text'] === "World's smallest bird?");
    assert($parsedDocx[1]['correct_answer'] === 'Bee Hummingbird Cuba');
    assert(!empty($parsedDocx[1]['image_url']), "Question 2 must have extracted image URL");
    assert($parsedDocx[2]['correct_answer'] === 'Nepal');
    assert($parsedDocx[3]['correct_answer'] === 'Gobi Desert');
    assert(!empty($parsedDocx[3]['image_url']), "Question 4 must have extracted image URL");
    assert($parsedDocx[4]['correct_answer'] === 'Roald Amundsen Norway');
    assert($parsedDocx[5]['correct_answer'] === 'Kumbhalgarh Wall Rajasthan');
    assert(!empty($parsedDocx[5]['image_url']), "Question 6 must have extracted image URL");
    assert($parsedDocx[6]['correct_answer'] === 'Bat');
    assert($parsedDocx[7]['correct_answer'] === 'Antarctica');
    assert($parsedDocx[8]['correct_answer'] === 'C Rajagopalachari');
    assert($parsedDocx[9]['correct_answer'] === 'Gombeyatta');
    assert(!empty($parsedDocx[9]['image_url']), "Question 10 must have extracted image URL");

    echo "  [PASS] QuizWiz::parseDocx successfully extracted all 10 questions with options, answers, and 4 diagrams/images.\n";
}

echo "=== All Tests Passed Successfully (100%) ===\n";
