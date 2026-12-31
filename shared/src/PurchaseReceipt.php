<?php
declare(strict_types=1);

namespace App;

use PDO;

/**
 * Generates branded PDF purchase receipts (via FPDF) stored privately outside public_html
 * and delivers idempotent receipt emails via Mailer.
 */
final class PurchaseReceipt
{
    public static function generatePdf(PDO $db, int $purchaseId, array $includedCourses = []): ?string
    {
        $stmt = $db->prepare("SELECT * FROM course_purchases WHERE id = ? LIMIT 1");
        $stmt->execute([$purchaseId]);
        $p = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$p) {
            return null;
        }

        if (!class_exists('\\FPDF')) {
            $autoload = dirname(__DIR__) . '/vendor/autoload.php';
            if (is_file($autoload)) {
                require_once $autoload;
            }
        }
        if (!class_exists('\\FPDF')) {
            $db->prepare("UPDATE course_purchases SET receipt_status = 'failed' WHERE id = ?")->execute([$purchaseId]);
            return null;
        }

        $receiptNo = (string)($p['receipt_number'] ?: ('REC-' . ($p['payment_source'] === 'classplus' ? 'CP' : 'IL') . '-' . date('Ymd') . '-' . str_pad((string)$purchaseId, 5, '0', STR_PAD_LEFT)));
        $pdfDir = Storage::privateRoot() . '/receipts';
        if (!is_dir($pdfDir)) {
            @mkdir($pdfDir, 0750, true);
        }
        $fileName = preg_replace('/[^a-zA-Z0-9._-]/', '_', $receiptNo) . '.pdf';
        $relPath  = 'receipts/' . $fileName;
        $fullPath = $pdfDir . '/' . $fileName;

        $pdf = new \FPDF('P', 'mm', 'A4');
        $pdf->AddPage();
        $pdf->SetAutoPageBreak(true, 15);

        // Header
        $pdf->SetFillColor(15, 23, 42);
        $pdf->Rect(0, 0, 210, 32, 'F');
        $pdf->SetTextColor(255, 255, 255);
        $pdf->SetFont('Arial', 'B', 16);
        $pdf->SetXY(14, 9);
        $pdf->Cell(120, 8, 'INFINITY LEARNING / QUIZWIZ', 0, 0, 'L');
        $pdf->SetFont('Arial', 'B', 12);
        $pdf->Cell(62, 8, 'PURCHASE RECEIPT', 0, 1, 'R');
        $pdf->SetFont('Arial', '', 9);
        $pdf->SetX(14);
        $pdf->Cell(182, 5, 'https://infintylearning.net | https://quizwiz.infintylearning.net | Support: india.futurenxt@gmail.com', 0, 1, 'L');

        $pdf->SetTextColor(30, 41, 59);
        $pdf->Ln(10);

        $sourceLabel = $p['payment_source'] === 'classplus'
            ? 'QUIZWIZ Application (Verified External Payment)'
            : 'Infinity Learning Website (Razorpay)';

        $taxCfg = [];
        try {
            $taxCfg = $db->query("SELECT seller_legal_name, seller_gstin, seller_state_code, tax_supply_mode FROM aiqc_pricing_config WHERE config_key = 'AIQC_2027' LIMIT 1")->fetch(PDO::FETCH_ASSOC) ?: [];
        } catch (\Throwable $e) {}
        $sellerName = trim((string)($taxCfg['seller_legal_name'] ?? ''));
        $sellerGstin = trim((string)($taxCfg['seller_gstin'] ?? ''));
        $taxSupplyMode = (string)($taxCfg['tax_supply_mode'] ?? 'unconfigured');
        $hasStatutoryTaxConfig = ($p['payment_source'] !== 'classplus') && $sellerName !== '' && $sellerGstin !== '' && $taxSupplyMode !== 'unconfigured';

        $rows = [
            ['Receipt Number', $receiptNo],
            ['Purchase Date', (string)$p['purchased_at']],
            ['Student Name', (string)$p['student_name']],
            ['Student Email', (string)$p['student_email']],
            ['Course / Package', (string)$p['course_name']],
            ['Purchase Type', ucwords(str_replace('_', ' ', (string)$p['purchase_type']))],
            ['Payment Source', $sourceLabel],
            ['External Order / Txn Ref', (string)$p['external_order_id']],
            ['Gateway Reference', (string)($p['gateway_reference'] ?: '—')],
            ['Payment Status', strtoupper((string)$p['payment_status'])],
            ['Verification Status', ucwords(str_replace('_', ' ', (string)$p['verification_status']))],
        ];
        if ($hasStatutoryTaxConfig) {
            $rows[] = ['Seller / GSTIN', $sellerName . ' (GSTIN: ' . $sellerGstin . (!empty($taxCfg['seller_state_code']) ? ', State: ' . $taxCfg['seller_state_code'] : '') . ')'];
        }
        if (!empty($p['promo_tier'])) {
            $tierLabel = $p['promo_tier'] === 'intro_500'
                ? 'First 1,000 Introductory Offer' . (!empty($p['promo_slot_number']) ? ' (Buyer #' . (int)$p['promo_slot_number'] . ' of 1,000)' : '')
                : ($p['promo_tier'] === 'regular_1200' ? 'Standard Annual Offer (After First 1,000)' : 'Monthly Challenger');
            $rows[] = ['Pricing Tier', $tierLabel];
        }

        $pdf->SetFont('Arial', '', 10);
        foreach ($rows as [$k, $v]) {
            $pdf->SetFont('Arial', 'B', 10);
            $pdf->Cell(58, 7, $k . ':', 0, 0, 'L');
            $pdf->SetFont('Arial', '', 10);
            $pdf->MultiCell(124, 7, iconv('UTF-8', 'ISO-8859-1//TRANSLIT', $v) ?: $v, 0, 'L');
        }

        $pdf->Ln(4);
        $pdf->SetDrawColor(203, 213, 225);
        $pdf->Line(14, $pdf->GetY(), 196, $pdf->GetY());
        $pdf->Ln(4);

        // Financials
        $cur = (string)($p['currency'] ?: 'INR');
        $isWebsiteDiscounted = $p['payment_source'] !== 'classplus' && !empty($p['original_price']) && (float)$p['original_price'] > (float)$p['amount'];
        if ($isWebsiteDiscounted) {
            $pdf->SetFont('Arial', 'B', 10);
            $pdf->Cell(130, 7, 'Original Course Price', 0, 0, 'L');
            $pdf->Cell(52, 7, $cur . ' ' . number_format((float)$p['original_price'], 2), 0, 1, 'R');

            if ((float)$p['discount'] > 0) {
                $pdf->SetFont('Arial', '', 10);
                $pdf->Cell(130, 7, 'Promotional Discount', 0, 0, 'L');
                $pdf->Cell(52, 7, '- ' . $cur . ' ' . number_format((float)$p['discount'], 2), 0, 1, 'R');
            }
            $pdf->SetFont('Arial', 'B', 10);
            $pdf->Cell(130, 7, 'Discounted Taxable Value', 0, 0, 'L');
            $pdf->Cell(52, 7, $cur . ' ' . number_format((float)$p['amount'], 2), 0, 1, 'R');
        } else {
            $pdf->SetFont('Arial', 'B', 10);
            $pdf->Cell(130, 7, $p['payment_source'] === 'classplus' ? 'Amount Before Discount' : 'Taxable Value', 0, 0, 'L');
            $pdf->Cell(52, 7, $cur . ' ' . number_format((float)$p['amount'], 2), 0, 1, 'R');

            if ((float)$p['discount'] > 0) {
                $pdf->SetFont('Arial', '', 10);
                $pdf->Cell(130, 7, 'Discount', 0, 0, 'L');
                $pdf->Cell(52, 7, '- ' . $cur . ' ' . number_format((float)$p['discount'], 2), 0, 1, 'R');
            }
        }
        if ((float)$p['tax_amount'] > 0) {
            $rateNum = !empty($p['gst_rate']) ? (float)$p['gst_rate'] : 18.0;
            $rateStr = rtrim(rtrim(number_format($rateNum, 2), '0'), '.');
            $gstLabel = $p['payment_source'] !== 'classplus'
                ? 'GST (' . $rateStr . '%)'
                : 'Tax / GST';
            $pdf->SetFont('Arial', '', 10);
            $pdf->Cell(130, 7, $gstLabel, 0, 0, 'L');
            $pdf->Cell(52, 7, $cur . ' ' . number_format((float)$p['tax_amount'], 2), 0, 1, 'R');

            if ($hasStatutoryTaxConfig) {
                $taxPaise = (int)round((float)$p['tax_amount'] * 100);
                if ($taxSupplyMode === 'intra_state_cgst_sgst') {
                    $cgstPaise = intdiv($taxPaise, 2);
                    $sgstPaise = $taxPaise - $cgstPaise;
                    $halfStr = rtrim(rtrim(number_format($rateNum / 2, 2), '0'), '.');
                    $pdf->SetFont('Arial', '', 9);
                    $pdf->Cell(130, 6, '  CGST (' . $halfStr . '%)', 0, 0, 'L');
                    $pdf->Cell(52, 6, $cur . ' ' . number_format($cgstPaise / 100, 2), 0, 1, 'R');
                    $pdf->Cell(130, 6, '  SGST (' . $halfStr . '%)', 0, 0, 'L');
                    $pdf->Cell(52, 6, $cur . ' ' . number_format($sgstPaise / 100, 2), 0, 1, 'R');
                } elseif ($taxSupplyMode === 'inter_state_igst') {
                    $pdf->SetFont('Arial', '', 9);
                    $pdf->Cell(130, 6, '  IGST (' . $rateStr . '%)', 0, 0, 'L');
                    $pdf->Cell(52, 6, $cur . ' ' . number_format($taxPaise / 100, 2), 0, 1, 'R');
                }
            }
        }
        $taxDetails = !empty($p['tax_details_json']) ? (json_decode((string)$p['tax_details_json'], true) ?: []) : [];
        if (!empty($taxDetails['handling_fee']) && (float)$taxDetails['handling_fee'] > 0) {
            $pdf->SetFont('Arial', '', 10);
            $pdf->Cell(130, 7, 'Internet Handling Fees (exclusive)', 0, 0, 'L');
            $pdf->Cell(52, 7, $cur . ' ' . number_format((float)$taxDetails['handling_fee'], 2), 0, 1, 'R');
        }
        if (!empty($taxDetails['handling_tax']) && (float)$taxDetails['handling_tax'] > 0) {
            $pdf->SetFont('Arial', '', 10);
            $pdf->Cell(130, 7, 'GST on Handling Fees', 0, 0, 'L');
            $pdf->Cell(52, 7, $cur . ' ' . number_format((float)$taxDetails['handling_tax'], 2), 0, 1, 'R');
        }
        $pdf->SetFont('Arial', 'B', 11);
        $pdf->SetFillColor(241, 245, 249);
        $pdf->Cell(130, 9, 'Total Amount Paid', 1, 0, 'L', true);
        $pdf->Cell(52, 9, $cur . ' ' . number_format((float)$p['final_amount'], 2), 1, 1, 'R', true);

        if (!empty($includedCourses)) {
            $pdf->Ln(5);
            $pdf->SetFont('Arial', 'B', 10);
            $pdf->Cell(182, 7, 'Included Monthly Challenger Courses (12):', 0, 1, 'L');
            $pdf->SetFont('Arial', '', 9);
            foreach ($includedCourses as $idx => $cname) {
                $pdf->Cell(91, 6, ($idx + 1) . '. ' . (iconv('UTF-8', 'ISO-8859-1//TRANSLIT', (string)$cname) ?: (string)$cname), 0, ($idx % 2 === 1) ? 1 : 0, 'L');
            }
            if (count($includedCourses) % 2 === 1) {
                $pdf->Ln();
            }
        }

        if ($p['payment_source'] === 'classplus') {
            $pdf->Ln(5);
            $pdf->SetFont('Arial', 'I', 9);
            $pdf->MultiCell(182, 5, 'Note: Original payment was collected via QUIZWIZ Application under reference ' . $p['external_order_id'] . ' and verified in Infinity Learning records.');
        } elseif (!$hasStatutoryTaxConfig) {
            $pdf->Ln(5);
            $pdf->SetFont('Arial', 'I', 8.5);
            $pdf->MultiCell(182, 5, 'Note: Payment receipt only (not a statutory GST tax invoice; seller GSTIN / place-of-supply details pending admin verification).');
        }

        $pdf->Ln(6);
        $pdf->SetFont('Arial', '', 8);
        $pdf->SetTextColor(100, 116, 139);
        $pdf->Cell(182, 5, 'This is a system-generated receipt from Infinity Learning / QuizWiz. For support, email india.futurenxt@gmail.com.', 0, 1, 'L');

        $pdf->Output('F', $fullPath);
        if (!is_file($fullPath)) {
            $db->prepare("UPDATE course_purchases SET receipt_status = 'failed' WHERE id = ?")->execute([$purchaseId]);
            return null;
        }
        @chmod($fullPath, 0640);

        $db->prepare("UPDATE course_purchases SET receipt_number = ?, receipt_pdf_path = ?, receipt_status = 'generated' WHERE id = ?")
           ->execute([$receiptNo, $relPath, $purchaseId]);

        return $relPath;
    }

    /**
     * Send purchase receipt email with PDF attached (idempotent unless $forceResend = true).
     */
    public static function sendEmailReceipt(PDO $db, int $purchaseId, bool $forceResend = false, array $includedCourses = [], bool $sendAdminCopy = true): bool
    {
        $stmt = $db->prepare("SELECT * FROM course_purchases WHERE id = ? LIMIT 1");
        $stmt->execute([$purchaseId]);
        $p = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$p) {
            return false;
        }
        if (!in_array($p['payment_status'], ['paid'], true) || !in_array($p['verification_status'], ['auto_verified', 'verified'], true)) {
            return false;
        }

        $relPath = (string)($p['receipt_pdf_path'] ?? '');
        if ($relPath === '' || !Storage::resolvePrivate($relPath)) {
            $relPath = (string)(self::generatePdf($db, $purchaseId, $includedCourses) ?? '');
        }
        $fullPdf = $relPath !== '' ? Storage::resolvePrivate($relPath) : null;

        $studentSent = ($p['email_status'] ?? '') === 'sent';
        if ($forceResend || !$studentSent) {
            $toEmail = trim((string)$p['student_email']);
            if (!filter_var($toEmail, FILTER_VALIDATE_EMAIL)) {
                $db->prepare("UPDATE course_purchases SET email_status = 'failed', email_attempts = email_attempts + 1, email_last_error = 'Invalid student email' WHERE id = ?")
                   ->execute([$purchaseId]);
                $studentSent = false;
            } else {
                $sourceDesc = $p['payment_source'] === 'classplus'
                    ? 'QUIZWIZ Application (Verified Reference: ' . htmlspecialchars((string)$p['external_order_id'], ENT_QUOTES, 'UTF-8') . ')'
                    : 'Infinity Learning Website (Order: ' . htmlspecialchars((string)$p['external_order_id'], ENT_QUOTES, 'UTF-8') . ')';

                $subject = 'Purchase Receipt ' . ($p['receipt_number'] ?: '') . ' — ' . $p['course_name'];
                $html = '<p>Dear ' . htmlspecialchars((string)$p['student_name'], ENT_QUOTES, 'UTF-8') . ',</p>'
                      . '<p>Thank you for your verified purchase on <strong>Infinity Learning / QuizWiz</strong>.</p>'
                      . '<ul>'
                      . '<li><strong>Receipt Number:</strong> ' . htmlspecialchars((string)$p['receipt_number'], ENT_QUOTES, 'UTF-8') . '</li>'
                      . '<li><strong>Course / Package:</strong> ' . htmlspecialchars((string)$p['course_name'], ENT_QUOTES, 'UTF-8') . '</li>'
                      . '<li><strong>Payment Source:</strong> ' . $sourceDesc . '</li>'
                      . '<li><strong>Amount Paid:</strong> ' . htmlspecialchars((string)$p['currency'], ENT_QUOTES, 'UTF-8') . ' ' . number_format((float)$p['final_amount'], 2) . '</li>'
                      . '<li><strong>Status:</strong> ' . htmlspecialchars(strtoupper((string)$p['payment_status']), ENT_QUOTES, 'UTF-8') . '</li>'
                      . '</ul>'
                      . '<p>Your PDF receipt is attached and is also available anytime in your <a href="https://quizwiz.infintylearning.net/dashboard">Student Dashboard</a>.</p>';

                $attachments = $fullPdf ? [['path' => $fullPdf, 'name' => basename($fullPdf)]] : [];
                $studentSent = Mailer::send($toEmail, $subject, $html, (string)$p['student_name'], null, $attachments);

                if ($studentSent) {
                    $db->prepare("UPDATE course_purchases SET email_status = 'sent', email_sent_at = NOW(), email_attempts = email_attempts + 1, email_last_error = NULL WHERE id = ?")
                       ->execute([$purchaseId]);
                } else {
                    $db->prepare("UPDATE course_purchases SET email_status = 'failed', email_attempts = email_attempts + 1, email_last_error = 'SMTP send failed or disabled' WHERE id = ?")
                       ->execute([$purchaseId]);
                }
            }
        }

        if ($sendAdminCopy) {
            try {
                self::sendAdminReceiptCopy($db, $purchaseId, false, $includedCourses);
            } catch (\Throwable $e) {
                error_log('PurchaseReceipt admin copy error: ' . $e->getMessage());
            }
        }

        return $studentSent;
    }

    /**
     * Send an accounts/admin copy of a verified purchase receipt (idempotent unless $forceResend = true).
     */
    public static function sendAdminReceiptCopy(PDO $db, int $purchaseId, bool $forceResend = false, array $includedCourses = []): bool
    {
        $stmt = $db->prepare("SELECT * FROM course_purchases WHERE id = ? LIMIT 1");
        $stmt->execute([$purchaseId]);
        $p = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$p) {
            return false;
        }
        if (!$forceResend && ($p['admin_email_status'] ?? '') === 'sent') {
            return true;
        }
        if (!in_array($p['payment_status'], ['paid'], true) || !in_array($p['verification_status'], ['auto_verified', 'verified'], true)) {
            return false;
        }

        $accountsEmail = '';
        try {
            $accountsEmail = trim((string)($db->query("SELECT accounts_email FROM aiqc_pricing_config WHERE config_key = 'AIQC_2027' LIMIT 1")->fetchColumn() ?: ''));
        } catch (\Throwable $e) {}

        if ($accountsEmail === '') {
            $db->prepare("UPDATE course_purchases SET admin_email_status = 'skipped', admin_email_last_error = 'Accounts email not configured' WHERE id = ?")
               ->execute([$purchaseId]);
            return false;
        }
        if (!filter_var($accountsEmail, FILTER_VALIDATE_EMAIL)) {
            $db->prepare("UPDATE course_purchases SET admin_email_status = 'failed', admin_email_attempts = admin_email_attempts + 1, admin_email_last_error = 'Invalid accounts email configuration' WHERE id = ?")
               ->execute([$purchaseId]);
            return false;
        }

        $relPath = (string)($p['receipt_pdf_path'] ?? '');
        if ($relPath === '' || !Storage::resolvePrivate($relPath)) {
            $relPath = (string)(self::generatePdf($db, $purchaseId, $includedCourses) ?? '');
        }
        $fullPdf = $relPath !== '' ? Storage::resolvePrivate($relPath) : null;

        $sourceLabel = $p['payment_source'] === 'classplus' ? 'QUIZWIZ Application' : 'Infinity Learning Website';
        $subject = '[Accounts Copy] Receipt ' . ($p['receipt_number'] ?: ('#' . $purchaseId)) . ' — ' . $p['course_name'];
        $html = '<p><strong>Accounts / Admin Receipt Copy</strong></p>'
              . '<ul>'
              . '<li><strong>Receipt Number:</strong> ' . htmlspecialchars((string)$p['receipt_number'], ENT_QUOTES, 'UTF-8') . '</li>'
              . '<li><strong>Student:</strong> ' . htmlspecialchars((string)$p['student_name'], ENT_QUOTES, 'UTF-8') . ' (' . htmlspecialchars((string)$p['student_email'], ENT_QUOTES, 'UTF-8') . ')</li>'
              . '<li><strong>Course / Package:</strong> ' . htmlspecialchars((string)$p['course_name'], ENT_QUOTES, 'UTF-8') . '</li>'
              . '<li><strong>Purchase Source:</strong> ' . $sourceLabel . '</li>'
              . '<li><strong>Order / Reference ID:</strong> ' . htmlspecialchars((string)$p['external_order_id'], ENT_QUOTES, 'UTF-8') . '</li>'
              . '<li><strong>Total Paid:</strong> ' . htmlspecialchars((string)$p['currency'], ENT_QUOTES, 'UTF-8') . ' ' . number_format((float)$p['final_amount'], 2) . '</li>'
              . '<li><strong>Verified At:</strong> ' . htmlspecialchars((string)($p['verified_at'] ?: $p['purchased_at']), ENT_QUOTES, 'UTF-8') . '</li>'
              . '</ul>';

        $attachments = $fullPdf ? [['path' => $fullPdf, 'name' => basename($fullPdf)]] : [];
        $sent = Mailer::send($accountsEmail, $subject, $html, 'Infinity Learning Accounts', null, $attachments);

        if ($sent) {
            $db->prepare("UPDATE course_purchases SET admin_email_status = 'sent', admin_email_sent_at = NOW(), admin_email_attempts = admin_email_attempts + 1, admin_email_last_error = NULL WHERE id = ?")
               ->execute([$purchaseId]);
        } else {
            $db->prepare("UPDATE course_purchases SET admin_email_status = 'failed', admin_email_attempts = admin_email_attempts + 1, admin_email_last_error = 'SMTP send failed or disabled' WHERE id = ?")
               ->execute([$purchaseId]);
        }
        return $sent;
    }
}
