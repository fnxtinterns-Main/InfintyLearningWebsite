<?php
declare(strict_types=1);

namespace App;

final class Certificate
{
    private const OUT_DIR  = UPLOAD_PATH . '/certificates';
    private const OUT_URL  = '/uploads/certificates';
    private const LOGO_DIR = PUBLIC_PATH . '/assets/img/partners';
    private const SIG_DIR  = PUBLIC_PATH . '/assets/img/signatures';

    // Brand colors
    private const NAVY      = [18, 42, 90];
    private const GOLD      = [190, 148, 32];
    private const DARK_GOLD = [140, 105, 20];
    private const TEXT_DARK = [30, 30, 30];

    public static function generate(
        int $studentUserId,
        string $studentName,
        string $type,
        string $eventTitle,
        string $issuerLine = 'Infinity Learning',
        ?string $rank = null,
        ?string $dateCompleted = null,
        ?string $schoolName = null
    ): array {
        $dateCompleted = $dateCompleted ?: date('d M Y');

        $pdf = new InfinityPDF();
        $pdf->AddPage('L', 'A4');
        $pdf->SetAutoPageBreak(false);

        self::render($pdf, $studentName, $type, $eventTitle, $rank, $dateCompleted);

        if (!is_dir(self::OUT_DIR)) {
            @mkdir(self::OUT_DIR, 0755, true);
        }
        $fname = 'cert_' . $type . '_' . $studentUserId . '_' . date('Ymd_His') . '_' . bin2hex(random_bytes(3)) . '.pdf';
        $fullPath = self::OUT_DIR . '/' . $fname;

        $pdf->Output('F', $fullPath);
        $relativeUrl = self::OUT_URL . '/' . $fname;

        $db = Database::connect();
        $db->prepare("
            INSERT INTO certificates
                (uuid, student_user_id, title, type, certificate_type, certificate_url,
                 file_path, issued_for, issued_by, issued_at, metadata)
            VALUES (?, ?, ?, ?, ?, ?, ?, 'activity', ?, NOW(), ?)
        ")->execute([
            Auth::uuid(),
            $studentUserId,
            'Certificate of ' . self::friendlyType($type),
            $type === 'participant' ? 'participation' : 'winner',
            $type,
            $relativeUrl,
            $relativeUrl,
            $_SESSION['user_id'] ?? null,
            json_encode([
                'event_title'    => $eventTitle,
                'rank'           => $rank,
                'date_completed' => $dateCompleted,
                'school_name'    => $schoolName,
            ]),
        ]);
        $certId = (int)$db->lastInsertId();

        Audit::log('certificate.generated', 'certificate', $certId, [
            'student_id' => $studentUserId, 'type' => $type,
        ]);

        return [
            'path'           => $relativeUrl,
            'file'           => $fname,
            'certificate_id' => $certId,
        ];
    }

    // =========================================================
    // RENDER
    // =========================================================

    private static function render(
        InfinityPDF $pdf,
        string $studentName,
        string $type,
        string $eventTitle,
        ?string $rank,
        string $date
    ): void {
        $W = 297;
        $H = 210;

        $isPodium = ($type !== 'participant') || (!empty($rank) && $rank !== 'Participant');
        $tplDir = PUBLIC_PATH . '/assets/img/certificates';
        $tplPath = $tplDir . '/' . ($isPodium ? 'cert_winner_template.jpg' : 'cert_participant_template.jpg');

        if (is_file($tplPath)) {
            $pdf->Image($tplPath, 0, 0, $W, $H, 'JPG');

            // Fix baked-in URL spelling under center Infinity Learning logo
            $pdf->SetFillColor(253, 249, 237);
            $pdf->Rect(122, 188.2, 53, 5.5, 'F');
            $pdf->SetTextColor(55, 65, 81);
            $pdf->SetFont('Helvetica', '', 9);
            $pdf->SetXY(122, 188.5);
            $pdf->Cell(53, 4.5, 'infintylearning.net', 0, 0, 'C');

            // Replace baked-in event title if a specific competition title is provided
            if (trim($eventTitle) !== '') {
                $pdf->SetFillColor(254, 250, 238);
                $pdf->Rect(40, 90.5, $W - 80, 11.5, 'F');
                $pdf->SetTextColor(...self::NAVY);
                $pdf->SetFont('Times', 'B', 15.5);
                $pdf->SetXY(40, 92.2);
                $pdf->Cell($W - 80, 7.5, mb_strtoupper(trim($eventTitle)), 0, 0, 'C');
            }

            // Student Name above first underline (x=144..227, line at y=122.8)
            $pdf->SetTextColor(0, 0, 0);
            $pdf->SetFont('Times', 'B', 13.5);
            $pdf->SetXY(144, 115.2);
            $pdf->Cell(83, 7, $studentName, 0, 0, 'L');

            // Winner/Rank above second underline on podium template (line at y=132.1)
            if ($isPodium) {
                $rankText = $rank ?: ($type === 'winner' ? '1st Place (Winner)' : '2nd Place (Runner-up)');
                $pdf->SetTextColor(...self::NAVY);
                $pdf->SetFont('Times', 'B', 13);
                $pdf->SetXY(144, 124.5);
                $pdf->Cell(83, 7, $rankText, 0, 0, 'L');
            }

            // Date of Completion (right of "Date of Completion:")
            $pdf->SetTextColor(0, 0, 0);
            $pdf->SetFont('Times', 'B', 12.5);
            $pdf->SetXY(144, 134.8);
            $pdf->Cell(83, 7, $date, 0, 0, 'L');
            return;
        }

        // ---- 1. Background ----
        $pdf->SetFillColor(255, 254, 250);
        $pdf->Rect(0, 0, $W, $H, 'F');

        // ---- 2. Navy outer border ----
        $pdf->SetFillColor(...self::NAVY);
        $pdf->Rect(0, 0, $W, 10, 'F');
        $pdf->Rect(0, $H - 10, $W, 10, 'F');
        $pdf->Rect(0, 0, 10, $H, 'F');
        $pdf->Rect($W - 10, 0, 10, $H, 'F');

        // ---- 3. Gold inner frame (double line) ----
        $pdf->SetDrawColor(...self::GOLD);
        $pdf->SetLineWidth(1.5);
        $pdf->Rect(14, 14, $W - 28, $H - 28);
        $pdf->SetLineWidth(0.3);
        $pdf->Rect(16.5, 16.5, $W - 33, $H - 33);

        // ---- 4. Corner flourishes ----
        self::drawCornerFlourish($pdf, 20, 20, 1, 1);
        self::drawCornerFlourish($pdf, $W - 20, 20, -1, 1);
        self::drawCornerFlourish($pdf, 20, $H - 20, 1, -1);
        self::drawCornerFlourish($pdf, $W - 20, $H - 20, -1, -1);

        // ---- 5. Top QuizWiz Logo + Title ----
        $isPodium = ($type !== 'participant') || (!empty($rank) && $rank !== 'Participant');
        $qwLogo = self::LOGO_DIR . '/quizwiz.jpeg';
        $titleTop = 22;
        if (is_file($qwLogo)) {
            self::drawLogoFitted($pdf, $qwLogo, ($W - 32) / 2, 18.5, 32, 13.5);
            $pdf->SetFont('Times', 'B', 8.5);
            $pdf->SetTextColor(...self::NAVY);
            $pdf->SetXY(0, 32.5);
            $pdf->Cell($W, 4, 'quizwiz.co.in', 0, 1, 'C');
            $titleTop = 37.5;
        }

        if (!$isPodium) {
            $pdf->SetTextColor(...self::NAVY);
            $pdf->SetFont('Times', 'B', 36);
            $pdf->SetXY(0, $titleTop);
            $pdf->Cell($W, 14, 'CERTIFICATE', 0, 1, 'C');

            $pdf->SetTextColor(...self::GOLD);
            $pdf->SetFont('Times', 'B', 22);
            $pdf->SetXY(0, $titleTop + 15);
            $pdf->Cell($W, 10, 'OF PARTICIPATION', 0, 1, 'C');

            $afterTitle = $titleTop + 28;
        } else {
            $pdf->SetTextColor(...self::GOLD);
            $pdf->SetFont('Times', 'B', 18);
            $pdf->SetXY(0, $titleTop);
            $pdf->Cell($W, 9, 'EXCELLENCE', 0, 1, 'C');

            $pdf->SetTextColor(...self::NAVY);
            $pdf->SetFont('Times', 'B', 42);
            $pdf->SetXY(0, $titleTop + 10);
            $pdf->Cell($W, 17, 'CERTIFICATE', 0, 1, 'C');

            $afterTitle = $titleTop + 30;
        }

        // ---- 6. Subtitle ----
        $pdf->SetTextColor(...self::TEXT_DARK);
        $pdf->SetFont('Times', 'B', 12.5);
        $pdf->SetXY(0, $afterTitle);
        $subtitle = !$isPodium
            ? 'This certificate is proudly presented to our Participant.'
            : 'This certificate is proudly presented to our Winner & Competitor.';
        $pdf->Cell($W, 7, $subtitle, 0, 1, 'C');

        // ---- 7. Competition name ----
        $pdf->SetTextColor(...self::GOLD);
        $pdf->SetFont('Times', 'BI', 16.5);
        $pdf->SetXY(0, $afterTitle + 9);
        $pdf->Cell($W, 8, $eventTitle, 0, 1, 'C');

        // ---- 8. Wishes line ----
        $pdf->SetTextColor(...self::TEXT_DARK);
        $pdf->SetFont('Times', 'I', 11.5);
        $pdf->SetXY(0, $afterTitle + 18);
        $pdf->Cell($W, 7, 'Infinity Learning wishes you the best for your future endeavours.', 0, 1, 'C');

        // ---- 9. Details block ----
        $pdf->SetTextColor(...self::TEXT_DARK);
        $pdf->SetFont('Times', '', 12.5);

        $labelX = 50;
        $valueX = 115;
        $rowY   = $afterTitle + 30;

        if (!$isPodium) {
            $pdf->SetXY($labelX, $rowY);
            $pdf->Cell(0, 7, 'This certificate is awarded for your active participation in the competition.', 0, 1, 'L');
            $rowY += 10;
        }

        // Name row
        $pdf->SetFont('Times', '', 12.5);
        $pdf->SetXY($labelX, $rowY);
        $pdf->Cell(0, 7, 'This is to certify that Mr./Ms.', 0, 0, 'L');
        $pdf->SetFont('Times', 'B', 13.5);
        $pdf->SetXY($valueX, $rowY);
        $pdf->Cell(130, 7, $studentName, 0, 0, 'L');
        self::drawDottedLine($pdf, $valueX, $rowY + 7, 130);
        $rowY += 11;

        // Rank row (skip for participant)
        if ($isPodium) {
            $pdf->SetFont('Times', '', 12.5);
            $pdf->SetXY($labelX, $rowY);
            $pdf->Cell(0, 7, 'Winner/Rank', 0, 0, 'L');
            $rankText = $rank ?: ($type === 'winner' ? '1st Place' : 'Runner-up');
            $pdf->SetFont('Times', 'B', 13.5);
            $pdf->SetXY($valueX, $rowY);
            $pdf->Cell(130, 7, $rankText, 0, 0, 'L');
            self::drawDottedLine($pdf, $valueX, $rowY + 7, 130);
            $rowY += 11;
        }

        // Date row
        $pdf->SetFont('Times', '', 12.5);
        $pdf->SetXY($labelX, $rowY);
        $pdf->Cell(0, 7, 'Date of Completion', 0, 0, 'L');
        $pdf->SetFont('Times', 'B', 13.5);
        $pdf->SetXY($valueX, $rowY);
        $pdf->Cell(130, 7, $date, 0, 0, 'L');
        self::drawDottedLine($pdf, $valueX, $rowY + 7, 130);

        // ---- 10. Three Signatures (FutureNxt, Infinity, Skitre) ----
        $sigSpecs = [
            ['file' => 'sig_futurenxt.png', 'label' => 'FutureNxt'],
            ['file' => 'sig_infinity.png',  'label' => 'Infinity Learning'],
            ['file' => 'sig_skitre.png',    'label' => 'Skitre'],
        ];
        $sigW = 58;
        $sigGap = 20;
        $sigStartX = ($W - (3 * $sigW + 2 * $sigGap)) / 2;
        $sigImgY = $H - 64;
        $sigLineY = $H - 49;

        $pdf->SetDrawColor(...self::TEXT_DARK);
        $pdf->SetLineWidth(0.35);
        foreach ($sigSpecs as $si => $sp) {
            $sx = $sigStartX + $si * ($sigW + $sigGap);
            $sigFile = self::SIG_DIR . '/' . $sp['file'];
            if (is_file($sigFile)) {
                self::drawLogoFitted($pdf, $sigFile, $sx + 6, $sigImgY, $sigW - 12, 14);
            }
            $pdf->Line($sx, $sigLineY, $sx + $sigW, $sigLineY);
            $pdf->SetFont('Times', 'B', 10.5);
            $pdf->SetTextColor(...self::TEXT_DARK);
            $pdf->SetXY($sx, $sigLineY + 1.5);
            $pdf->Cell($sigW, 5, $sp['label'], 0, 0, 'C');
        }

        // ---- 11. Logo strip (inside the gold frame) ----
        self::drawLogoStrip($pdf, $W, $H);
    }

    // =========================================================
    // DECORATIVE HELPERS
    // =========================================================

    private static function drawCornerFlourish(InfinityPDF $pdf, float $x, float $y, int $sx, int $sy): void
    {
        $pdf->SetDrawColor(...self::GOLD);
        $pdf->SetLineWidth(0.4);

        for ($i = 1; $i <= 3; $i++) {
            $r = 2.5 + $i * 1.3;
            $startAngle = $sy > 0 ? ($sx > 0 ? 180 : 270) : ($sx > 0 ? 90 : 0);
            $endAngle   = $sy > 0 ? ($sx > 0 ? 270 : 360) : ($sx > 0 ? 180 : 90);
            $pdf->Arc($x, $y, $r, $r, $startAngle, $endAngle);
        }
    }

    /**
     * Show only 6 main logos, sized to fit comfortably inside the gold frame.
     */
    private static function drawLogoStrip(InfinityPDF $pdf, float $W, float $H): void
    {
        // Which logos to show, in order: FutureNxt, Infinity, Skitre
        $preferred = [
            'futurenxt.jpeg',
            'infinity.png',
            'skitre.jpeg',
        ];

        $available = [];
        foreach ($preferred as $file) {
            if (is_file(self::LOGO_DIR . '/' . $file)) {
                $available[] = $file;
            }
        }
        if (!$available && is_dir(self::LOGO_DIR)) {
            foreach (scandir(self::LOGO_DIR) as $f) {
                if (preg_match('/\.(png|jpg|jpeg)$/i', $f)) {
                    $available[] = $f;
                    if (count($available) >= 6) break;
                }
            }
        }
        if (!$available) return;

        // ---- Layout (fits inside the gold frame safely) ----
        $stripH = 13;
        $stripY = $H - 36;            // leaves room for URL label above bottom gold frame
        $slotW  = 42;
        $gap    = 10;
        $count  = count($available);
        $totalW = $count * $slotW + ($count - 1) * $gap;
        $startX = ($W - $totalW) / 2;
        $y      = $stripY;

        $logoUrls = [
            'futurenxt.jpeg' => 'futurenxt.online',
            'infinity.png'   => 'infintylearning.net',
            'skitre.jpeg'    => 'skitre.ai',
        ];

        // Divider line above strip
        $pdf->SetDrawColor(...self::GOLD);
        $pdf->SetLineWidth(0.4);
        $pdf->Line(24, $stripY - 3, $W - 24, $stripY - 3);

        foreach ($available as $i => $file) {
            $path  = self::LOGO_DIR . '/' . $file;
            $slotX = $startX + $i * ($slotW + $gap);

            // White card with gold border
            $pdf->SetFillColor(255, 255, 255);
            $pdf->SetDrawColor(...self::GOLD);
            $pdf->SetLineWidth(0.2);
            $pdf->Rect($slotX, $y, $slotW, $stripH, 'DF');

            // Logo inside
            self::drawLogoFitted(
                $pdf,
                $path,
                $slotX + 2,
                $y + 1.5,
                $slotW - 4,
                $stripH - 3,
                0.9
            );

            if (!empty($logoUrls[$file])) {
                $pdf->SetFont('Times', 'B', 8.5);
                $pdf->SetTextColor(...self::NAVY);
                $pdf->SetXY($slotX, $y + $stripH + 0.8);
                $pdf->Cell($slotW, 4, $logoUrls[$file], 0, 0, 'C');
            }
        }
    }

    /**
     * Place an image inside a bounding box, preserving aspect ratio.
     * Detects the real image type from file contents (PNG/JPEG/etc.), ignoring the extension.
     */
    private static function drawLogoFitted(
        InfinityPDF $pdf,
        string $path,
        float $x,
        float $y,
        float $w,
        float $h,
        float $maxWidthRatio = 1.0
    ): void {
        if (!is_file($path)) return;

        $type = self::detectImageType($path);
        if (!$type) {
            error_log('Logo not a valid image: ' . basename($path));
            return;
        }

        $info = @getimagesize($path);
        if (!$info) return;

        $imgW = (float)$info[0];
        $imgH = (float)$info[1];
        if ($imgW <= 0 || $imgH <= 0) return;

        $imgRatio = $imgW / $imgH;
        $boxRatio = $w / $h;

        if ($imgRatio > $boxRatio) {
            $drawW = $w * $maxWidthRatio;
            $drawH = $drawW / $imgRatio;
            $drawX = $x + ($w - $drawW) / 2;
            $drawY = $y + ($h - $drawH) / 2;
        } else {
            $drawH = $h;
            $drawW = $h * $imgRatio;
            $drawX = $x + ($w - $drawW) / 2;
            $drawY = $y;
        }

        try {
            $pdf->Image($path, $drawX, $drawY, $drawW, $drawH, $type);
        } catch (\Throwable $e) {
            error_log('Logo draw failed: ' . basename($path) . ' — ' . $e->getMessage());
        }
    }

    /**
     * Detect the real image type from file contents.
     * Returns 'PNG' | 'JPEG' | 'GIF' | 'WEBP' | null
     */
    private static function detectImageType(string $path): ?string
    {
        $fh = @fopen($path, 'rb');
        if (!$fh) return null;
        $bytes = fread($fh, 12);
        fclose($fh);
        if ($bytes === false || strlen($bytes) < 4) return null;

        if (strncmp($bytes, "\x89PNG", 4) === 0) return 'PNG';
        if (strncmp($bytes, "\xFF\xD8\xFF", 3) === 0) return 'JPEG';
        if (strncmp($bytes, 'GIF8', 4) === 0) return 'GIF';
        if (strncmp($bytes, 'RIFF', 4) === 0 && substr($bytes, 8, 4) === 'WEBP') return 'WEBP';

        return null;
    }

    private static function drawDottedLine(InfinityPDF $pdf, float $x1, float $y, float $length): void
    {
        $pdf->SetDrawColor(...self::TEXT_DARK);
        $pdf->SetLineWidth(0.3);

        $x = $x1;
        $end = $x1 + $length;
        while ($x < $end) {
            $pdf->Line($x, $y, min($x + 1.2, $end), $y);
            $x += 1.8;
        }
    }

    // =========================================================
    // MISC HELPERS
    // =========================================================

    private static function friendlyType(string $type): string
    {
        return match ($type) {
            'winner'      => 'Achievement',
            'runner_up'   => 'Runner-up',
            'participant' => 'Participation',
            default       => 'Participation',
        };
    }

    public static function resolveFile(string $publicUrl): ?string
    {
        if (!str_starts_with($publicUrl, self::OUT_URL)) return null;
        $file = basename($publicUrl);
        $path = self::OUT_DIR . '/' . $file;
        return is_file($path) ? $path : null;
    }

    public static function listForStudent(int $studentUserId, int $limit = 100): array
    {
        $stmt = Database::connect()->prepare("
            SELECT c.*, u.email AS student_email,
                   s.full_name AS student_name,
                   sc.name AS school_name
            FROM certificates c
            LEFT JOIN users u    ON u.id = c.student_user_id
            LEFT JOIN students s ON s.user_id = u.id
            LEFT JOIN schools sc ON sc.id = u.school_id
            WHERE c.student_user_id = ?
            ORDER BY c.issued_at DESC
            LIMIT ?
        ");
        $stmt->bindValue(1, $studentUserId, \PDO::PARAM_INT);
        $stmt->bindValue(2, $limit, \PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->fetchAll();
    }

    public static function listForAdmin(?int $schoolId = null, ?string $type = null, ?string $q = null, int $limit = 200): array
    {
        $db = Database::connect();
        $sql = "
            SELECT c.*, u.email AS student_email, u.school_id AS student_school_id,
                   s.full_name AS student_name, s.profile_image,
                   sc.name AS school_name
            FROM certificates c
            LEFT JOIN users u    ON u.id = c.student_user_id
            LEFT JOIN students s ON s.user_id = u.id
            LEFT JOIN schools sc ON sc.id = u.school_id
            WHERE 1=1
        ";
        $params = [];
        if ($schoolId === -1) {
            // super admin
        } elseif (!empty($schoolId)) {
            $sql .= " AND u.school_id = ?";
            $params[] = (int)$schoolId;
        }
        if ($type && in_array($type, ['winner','runner_up','participant'], true)) {
            $sql .= " AND c.certificate_type = ?";
            $params[] = $type;
        }
        if ($q) {
            $sql .= " AND (c.title LIKE ? OR s.full_name LIKE ? OR u.email LIKE ?)";
            $like = '%' . $q . '%';
            $params[] = $like; $params[] = $like; $params[] = $like;
        }
        $sql .= " ORDER BY c.issued_at DESC LIMIT " . (int)$limit;
        $stmt = $db->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll();
    }

    public static function countForStudent(int $studentUserId, ?string $type = null): int
    {
        $sql = "SELECT COUNT(*) FROM certificates WHERE student_user_id = ?";
        $params = [$studentUserId];
        if ($type) { $sql .= " AND certificate_type = ?"; $params[] = $type; }
        $stmt = Database::connect()->prepare($sql);
        $stmt->execute($params);
        return (int)$stmt->fetchColumn();
    }

    public static function hasCourseCertificate(int $studentUserId, string $eventTitle, ?string $rank = null): bool
    {
        foreach (self::listForStudent($studentUserId, 200) as $cert) {
            $meta = json_decode((string)($cert['metadata'] ?? '{}'), true);
            if (!is_array($meta) || ($meta['event_title'] ?? '') !== $eventTitle) {
                continue;
            }
            if ($rank === null || ($meta['rank'] ?? '') === $rank) {
                return true;
            }
        }
        return false;
    }

    public static function typeMeta(string $type): array
    {
        return match ($type) {
            'winner'      => ['label' => '🏆 Winner',      'badge' => 'success'],
            'runner_up'   => ['label' => '🥈 Runner-up',   'badge' => 'primary'],
            'participant' => ['label' => '🎓 Participant', 'badge' => 'info'],
            default       => ['label' => '🎓 Participant', 'badge' => 'muted'],
        };
    }
}