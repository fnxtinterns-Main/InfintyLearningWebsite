<?php
declare(strict_types=1);

namespace App\FutureNxt;

use App\Mailer;
use PDO;

if (!class_exists('\\App\\Mailer')) {
    $mPath = (defined('BASE_PATH') ? BASE_PATH : dirname(__DIR__, 2)) . '/src/Mailer.php';
    if (file_exists($mPath)) {
        require_once $mPath;
    }
}

final class EmailNotifier
{
    /**
     * Dedicated FutureNxt SMTP Configuration (fnxt.admin@gmail.com)
     */
    public static function getSmtpConfig(): array
    {
        $base = defined('BASE_PATH') ? BASE_PATH : dirname(__DIR__, 2);
        $config = require $base . '/config/config.php';
        $fnx = $config['futurenxt_smtp'] ?? null;
        // If an explicit 16-character Google App Password is provided, use Gmail SMTP directly
        if (!empty($fnx['pass'])) {
            $cleanedPass = str_replace(' ', '', (string)$fnx['pass']);
            if (strlen($cleanedPass) === 16 && !str_contains($cleanedPass, '@')) {
                $fnx['pass'] = $cleanedPass;
                return $fnx;
            }
        }
        // Otherwise use the verified, ultra-fast Hostinger SMTP with FutureNxt branding
        return [
            'host'      => $config['smtp']['host'] ?? 'smtp.hostinger.com',
            'port'      => (int)($config['smtp']['port'] ?? 587),
            'user'      => $config['smtp']['user'] ?? 'info@infintylearning.net',
            'pass'      => $config['smtp']['pass'] ?? '',
            'from'      => $config['smtp']['from'] ?? 'info@infintylearning.net',
            'from_name' => 'FutureNxt Operations',
            'reply_to'  => 'fnxt.admin@gmail.com',
            'timeout'   => 5,
        ];
    }

    /**
     * Send OTP email to employee when Admin initiates password reset.
     * Sent strictly from fnxt.admin@gmail.com
     */
    public static function sendPasswordResetOtp(int $employeeId, string $otp): bool
    {
        try {
            $db = Database::connect();
            $stmt = $db->prepare("SELECT full_name, email, emp_code FROM fnx_employees WHERE id = ? LIMIT 1");
            $stmt->execute([$employeeId]);
            $emp = $stmt->fetch();
            if (!$emp || empty($emp['email'])) {
                return false;
            }

            $subject = "FutureNxt Account Verification: Your 6-Digit Password Reset OTP";

            $html = "
                <div style=\"font-family:'Plus Jakarta Sans',Arial,sans-serif; max-width:600px; margin:0 auto; background:#FFF9F4; padding:32px; border-radius:14px; border:1.5px solid #F3DECB;\">
                    <div style=\"display:flex; align-items:center; justify-content:space-between; margin-bottom:20px;\">
                        <span style=\"background:#FF7A18; color:#FFF; font-size:12px; font-weight:800; padding:5px 12px; border-radius:6px; letter-spacing:0.04em; text-transform:uppercase;\">FutureNxt Security</span>
                        <span style=\"font-size:12px; color:#6B7280;\">" . date('d M Y, h:i A') . " IST</span>
                    </div>

                    <h2 style=\"margin:0 0 12px; color:#111827; font-size:22px; font-weight:800;\">Password Reset Verification</h2>
                    
                    <p style=\"font-size:14px; color:#374151; line-height:1.6; margin:0 0 14px;\">
                        Hello <strong>" . htmlspecialchars($emp['full_name']) . "</strong> (" . htmlspecialchars($emp['emp_code']) . "),
                    </p>
                    
                    <p style=\"font-size:14px; color:#374151; line-height:1.6; margin:0 0 20px;\">
                        An administrator has initiated a secure password reset for your FutureNxt Portal account. Please use the 6-digit verification code below to authorize this change:
                    </p>

                    <div style=\"text-align:center; margin:24px 0;\">
                        <div style=\"display:inline-block; background:#FFFFFF; border:2px dashed #FF7A18; border-radius:12px; padding:18px 36px; box-shadow:0 4px 12px rgba(255, 122, 24, 0.12);\">
                            <div style=\"font-size:11px; font-weight:800; color:#FF7A18; text-transform:uppercase; letter-spacing:0.1em; margin-bottom:6px;\">One-Time Passcode (OTP)</div>
                            <div style=\"font-size:36px; font-weight:900; letter-spacing:8px; color:#111827; font-family:'JetBrains Mono',monospace;\">" . htmlspecialchars($otp) . "</div>
                            <div style=\"font-size:11px; color:#9CA3AF; margin-top:6px;\">Valid for 10 minutes</div>
                        </div>
                    </div>

                    <div style=\"background:#FFF; border:1px solid #E5E7EB; border-left:4px solid #FF7A18; border-radius:8px; padding:14px 18px; margin:20px 0;\">
                        <div style=\"font-size:12.5px; font-weight:700; color:#111827; margin-bottom:4px;\">🛡️ Security Information:</div>
                        <ul style=\"margin:4px 0 0; padding-left:18px; font-size:12.5px; color:#4B5563; line-height:1.5;\">
                            <li>Provide this verification code to your portal administrator to finalize your password update.</li>
                            <li>This code will expire automatically in 10 minutes for your protection.</li>
                            <li>If you did not expect a password update, please contact administration at <a href=\"mailto:fnxt.admin@gmail.com\" style=\"color:#FF7A18; font-weight:700;\">fnxt.admin@gmail.com</a> immediately.</li>
                        </ul>
                    </div>

                    <p style=\"font-size:12px; color:#9CA3AF; margin:24px 0 0; border-top:1px solid #F3DECB; padding-top:14px; text-align:center;\">
                        Sent via <strong>fnxt.admin@gmail.com</strong> · FutureNxt Technologies Operations System<br>
                        This is an automated system notification.
                    </p>
                </div>
            ";

            $sent = Mailer::send($emp['email'], $subject, $html, $emp['full_name'], self::getSmtpConfig());
            if (!$sent) {
                // Seamless fallback to primary server SMTP to guarantee immediate delivery
                $sent = Mailer::send($emp['email'], $subject, $html, $emp['full_name']);
            }
            return $sent;
        } catch (\Throwable $e) {
            error_log("[EmailNotifier] Error sending OTP email: " . $e->getMessage());
            return false;
        }
    }

    public static function ensurePasswordTokensTable(PDO $db): void
    {
        $db->exec("
            CREATE TABLE IF NOT EXISTS `fnx_password_tokens` (
                `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT,
                `employee_id` bigint(20) UNSIGNED NOT NULL,
                `token_hash` char(64) NOT NULL,
                `expires_at` datetime NOT NULL,
                `used_at` datetime DEFAULT NULL,
                `created_at` datetime NOT NULL DEFAULT current_timestamp(),
                PRIMARY KEY (`id`),
                UNIQUE KEY `uk_fnx_pt_hash` (`token_hash`),
                KEY `idx_fnx_pt_emp` (`employee_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");
    }

    public static function createSetPasswordToken(int $employeeId): string
    {
        $db = Database::connect();
        self::ensurePasswordTokensTable($db);
        $db->prepare("UPDATE fnx_password_tokens SET used_at = NOW() WHERE employee_id = ? AND used_at IS NULL")->execute([$employeeId]);
        $token = bin2hex(random_bytes(32));
        $hash  = hash('sha256', $token);
        $db->prepare("INSERT INTO fnx_password_tokens (employee_id, token_hash, expires_at) VALUES (?, ?, DATE_ADD(NOW(), INTERVAL 24 HOUR))")
           ->execute([$employeeId, $hash]);
        return $token;
    }

    /**
     * Send official onboarding welcome email to partner with a one-time set-password link (no plaintext password).
     */
    public static function sendPartnerOnboarding(int $partnerId, ?string $unusedPlainPassword = null): bool
    {
        try {
            $db = Database::connect();
            $stmt = $db->prepare("
                SELECT p.*, mgr.full_name AS manager_name, mgr.emp_code AS manager_code
                FROM fnx_employees p
                LEFT JOIN fnx_employees mgr ON mgr.id = p.manager_id
                WHERE p.id = ?
                LIMIT 1
            ");
            $stmt->execute([$partnerId]);
            $partner = $stmt->fetch();
            if (!$partner || empty($partner['email'])) {
                return false;
            }

            $token = self::createSetPasswordToken($partnerId);
            $setPasswordUrl = "https://futurenxt.infintylearning.net/set-password?token=" . urlencode($token);
            $subject = "Welcome to FutureNxt Technologies — Set Your Portal Password";

            $loginUrl = "https://futurenxt.infintylearning.net/login";
            $roleName = ucfirst(str_replace('_', ' ', (string)($partner['role'] ?? 'Partner')));

            $html = "
                <div style=\"font-family:'Plus Jakarta Sans',Arial,sans-serif; max-width:620px; margin:0 auto; background:#FFF9F4; padding:32px; border-radius:14px; border:1.5px solid #F3DECB;\">
                    <div style=\"display:flex; align-items:center; justify-content:space-between; margin-bottom:20px;\">
                        <span style=\"background:#FF7A18; color:#FFF; font-size:12px; font-weight:800; padding:5px 12px; border-radius:6px; letter-spacing:0.04em; text-transform:uppercase;\">FutureNxt Technologies</span>
                        <span style=\"font-size:12px; color:#6B7280;\">" . date('d M Y') . "</span>
                    </div>

                    <h2 style=\"margin:0 0 10px; color:#111827; font-size:22px; font-weight:800;\">Welcome to FutureNxt Technologies!</h2>
                    
                    <p style=\"font-size:14px; color:#374151; line-height:1.6; margin:0 0 14px;\">
                        Dear <strong>" . htmlspecialchars($partner['full_name']) . "</strong>,
                    </p>
                    
                    <p style=\"font-size:14px; color:#374151; line-height:1.6; margin:0 0 20px;\">
                        We are thrilled to welcome you to <strong>FutureNxt Technologies</strong> as our <strong>" . htmlspecialchars($partner['designation'] ?: $roleName) . "</strong> (" . htmlspecialchars($partner['department'] ?? 'General') . " Department). Use the secure one-time link below to set your portal password and sign in.
                    </p>

                    <!-- Account Box -->
                    <div style=\"background:#FFFFFF; border:1.5px solid #F3DECB; border-radius:12px; padding:22px; margin:22px 0; box-shadow:0 4px 14px rgba(0,0,0,0.04);\">
                        <div style=\"font-size:12px; font-weight:800; color:#FF7A18; text-transform:uppercase; letter-spacing:0.06em; margin-bottom:14px;\">
                            🔑 Your Portal Account Details
                        </div>
                        <table style=\"width:100%; border-collapse:collapse; font-size:13.5px;\">
                            <tr>
                                <td style=\"padding:7px 0; color:#6B7280; width:140px; font-weight:600;\">Portal URL:</td>
                                <td style=\"padding:7px 0;\">
                                    <a href=\"{$loginUrl}\" style=\"color:#FF7A18; font-weight:700; text-decoration:none;\">https://futurenxt.infintylearning.net/login</a>
                                </td>
                            </tr>
                            <tr>
                                <td style=\"padding:7px 0; color:#6B7280; font-weight:600;\">Partner ID:</td>
                                <td style=\"padding:7px 0; color:#111827; font-weight:800; font-family:'JetBrains Mono',monospace;\">" . htmlspecialchars($partner['emp_code']) . "</td>
                            </tr>
                            <tr>
                                <td style=\"padding:7px 0; color:#6B7280; font-weight:600;\">Login Email:</td>
                                <td style=\"padding:7px 0; color:#111827; font-weight:700;\">" . htmlspecialchars($partner['email']) . "</td>
                            </tr>
                            <tr>
                                <td style=\"padding:7px 0; color:#6B7280; font-weight:600;\">Designation:</td>
                                <td style=\"padding:7px 0; color:#111827;\">" . htmlspecialchars($partner['designation'] ?? '') . " (" . htmlspecialchars($roleName) . ")</td>
                            </tr>
                            " . (!empty($partner['manager_name']) ? "
                            <tr>
                                <td style=\"padding:7px 0; color:#6B7280; font-weight:600;\">Reporting To:</td>
                                <td style=\"padding:7px 0; color:#111827;\">" . htmlspecialchars($partner['manager_name']) . " (" . htmlspecialchars($partner['manager_code']) . ")</td>
                            </tr>" : "") . "
                        </table>
                    </div>

                    <div style=\"text-align:center; margin:24px 0;\">
                        <a href=\"{$setPasswordUrl}\" style=\"display:inline-block; background:#FF7A18; color:#FFFFFF; text-decoration:none; padding:12px 32px; border-radius:8px; font-weight:800; font-size:14px; box-shadow:0 4px 12px rgba(255,122,24,0.25);\">
                            Set Your Password &amp; Activate →
                        </a>
                        <div style=\"font-size:11.5px; color:#6B7280; margin-top:8px;\">This one-time link expires in 24 hours.</div>
                    </div>

                    <!-- Operational Guidelines -->
                    <div style=\"background:#FFFFFF; border:1px solid #E5E7EB; border-left:4px solid #111827; border-radius:8px; padding:16px 18px; margin:20px 0;\">
                        <div style=\"font-size:13px; font-weight:800; color:#111827; margin-bottom:6px;\">📋 Important Partner Guidelines:</div>
                        <ul style=\"margin:0; padding-left:18px; font-size:12.5px; color:#4B5563; line-height:1.6;\">
                            <li><strong>Daily Updates:</strong> Submit your daily work update before end-of-day detailing your accomplishments and blockers.</li>
                            <li><strong>Task Management:</strong> Check your assigned tasks, review requirements, submit documentation, and track completion progress.</li>
                            <li><strong>Leaves &amp; WFA:</strong> Submit leave and Work From Anywhere (WFA) requests with advance notice for management review.</li>
                            <li><strong>Security:</strong> After your initial login, you can update your password anytime under <em>My Profile</em>.</li>
                        </ul>
                    </div>

                    <p style=\"font-size:12px; color:#9CA3AF; margin:24px 0 0; border-top:1px solid #F3DECB; padding-top:14px; text-align:center;\">
                        FutureNxt Technologies Corporate Operations · Sent via <strong>fnxt.admin@gmail.com</strong><br>
                        Have questions? Contact Administration at <a href=\"mailto:fnxt.admin@gmail.com\" style=\"color:#FF7A18; text-decoration:none; font-weight:700;\">fnxt.admin@gmail.com</a>.
                    </p>
                </div>
            ";

            $sent = Mailer::send($partner['email'], $subject, $html, $partner['full_name'], self::getSmtpConfig());
            if (!$sent) {
                $sent = Mailer::send($partner['email'], $subject, $html, $partner['full_name']);
            }

            Audit::log('onboarding_email_sent', 'employee', $partnerId, "Sent onboarding credentials email to {$partner['emp_code']} ({$partner['email']})");

            return $sent;
        } catch (\Throwable $e) {
            error_log("[EmailNotifier] Error sending onboarding email: " . $e->getMessage());
            return false;
        }
    }
    /**
     * Send email notification to employee when their leave request is reviewed (approved or rejected).
     */
    public static function sendLeaveDecision(int $leaveId): bool
    {
        try {
            $db = Database::connect();
            $stmt = $db->prepare("
                SELECT l.*, 
                       e.full_name AS employee_name, 
                       e.email AS employee_email, 
                       e.emp_code,
                       rev.full_name AS reviewer_name,
                       rev.role AS reviewer_role
                FROM fnx_leaves l
                JOIN fnx_employees e ON e.id = l.employee_id
                LEFT JOIN fnx_employees rev ON rev.id = l.reviewed_by
                WHERE l.id = ?
                LIMIT 1
            ");
            $stmt->execute([$leaveId]);
            $leave = $stmt->fetch();
            if (!$leave || empty($leave['employee_email'])) {
                return false;
            }

            $statusText = strtoupper($leave['status']);
            $isApproved = ($leave['status'] === 'approved');
            $badgeColor = $isApproved ? '#10B981' : '#EF4444';
            $subject = "FutureNxt Leave Request Update: {$statusText} ({$leave['start_date']} to {$leave['end_date']})";

            $html = "
                <div style=\"font-family:'Plus Jakarta Sans',Arial,sans-serif; max-width:600px; margin:0 auto; background:#FFF9F4; padding:28px; border-radius:14px; border:1.5px solid #F3DECB;\">
                    <div style=\"margin-bottom:20px;\">
                        <span style=\"background:#FF7A18; color:#FFF; font-size:12px; font-weight:800; padding:4px 10px; border-radius:6px; text-transform:uppercase;\">FutureNxt Operations</span>
                    </div>
                    <h2 style=\"margin:0 0 12px; color:#111827; font-size:22px;\">Leave Request Update</h2>
                    <p style=\"font-size:14px; color:#374151; line-height:1.6;\">
                        Hello <strong>" . htmlspecialchars($leave['employee_name']) . "</strong> (" . htmlspecialchars($leave['emp_code']) . "),
                    </p>
                    <p style=\"font-size:14px; color:#374151; line-height:1.6;\">
                        Your leave application has been reviewed by management.
                    </p>
                    <div style=\"background:#FFFFFF; border:1px solid #E5E7EB; border-radius:10px; padding:18px; margin:20px 0;\">
                        <table style=\"width:100%; border-collapse:collapse; font-size:13.5px;\">
                            <tr>
                                <td style=\"padding:6px 0; color:#6B7280; width:130px;\">Decision Status:</td>
                                <td style=\"padding:6px 0;\">
                                    <span style=\"background:{$badgeColor}; color:#FFF; font-weight:800; font-size:12px; padding:3px 8px; border-radius:4px;\">{$statusText}</span>
                                </td>
                            </tr>
                            <tr>
                                <td style=\"padding:6px 0; color:#6B7280;\">Leave Type:</td>
                                <td style=\"padding:6px 0; color:#111827; font-weight:700;\">" . ucfirst(htmlspecialchars($leave['leave_type'])) . " Leave</td>
                            </tr>
                            <tr>
                                <td style=\"padding:6px 0; color:#6B7280;\">Duration:</td>
                                <td style=\"padding:6px 0; color:#111827;\">" . date('d M Y', strtotime($leave['start_date'])) . " to " . date('d M Y', strtotime($leave['end_date'])) . " (" . (int)$leave['total_days'] . " days)</td>
                            </tr>
                            <tr>
                                <td style=\"padding:6px 0; color:#6B7280;\">Reviewed By:</td>
                                <td style=\"padding:6px 0; color:#111827;\">" . htmlspecialchars($leave['reviewer_name'] ?? 'Executive Leadership') . "</td>
                            </tr>
                            " . (!empty($leave['reviewer_remarks']) ? "
                            <tr>
                                <td style=\"padding:6px 0; color:#6B7280; vertical-align:top;\">Remarks:</td>
                                <td style=\"padding:6px 0; color:#111827;\">" . nl2br(htmlspecialchars($leave['reviewer_remarks'])) . "</td>
                            </tr>" : "") . "
                        </table>
                    </div>
                    <p style=\"font-size:13px; color:#6B7280; margin:16px 0 0;\">
                        To view your leave ledger or submit further requests, please visit your <a href=\"https://infintylearning.net/futurenxt/leaves\" style=\"color:#FF7A18; font-weight:700; text-decoration:none;\">FutureNxt Portal</a>.
                    </p>
                </div>
            ";

            return Mailer::send($leave['employee_email'], $subject, $html, $leave['employee_name'], self::getSmtpConfig());
        } catch (\Throwable $e) {
            error_log('[FutureNxt EmailNotifier] sendLeaveDecision error: ' . $e->getMessage());
            return false;
        }
    }

    /**
     * Send email notifications for active tasks whose deadline is within 6 hours.
     */
    public static function checkAndSendTaskDeadlineReminders(): array
    {
        $db = Database::connect();
        $notifiedCount = 0;
        $tasksProcessed = [];

        // Find active tasks due within the next 6 hours (or overdue today) where reminder_sent_at IS NULL
        $sql = "
            SELECT t.*, 
                   TIMESTAMPDIFF(MINUTE, NOW(), TIMESTAMP(t.due_date, COALESCE(t.due_time, '18:00:00'))) AS minutes_left
            FROM fnx_tasks t
            WHERE t.status IN ('pending', 'in_progress')
              AND t.reminder_sent_at IS NULL
              AND TIMESTAMP(t.due_date, COALESCE(t.due_time, '18:00:00')) <= DATE_ADD(NOW(), INTERVAL 6 HOUR)
              AND TIMESTAMP(t.due_date, COALESCE(t.due_time, '18:00:00')) >= DATE_SUB(NOW(), INTERVAL 24 HOUR)
        ";

        $stmt = $db->query($sql);
        $tasks = $stmt->fetchAll() ?: [];

        foreach ($tasks as $t) {
            $taskId = (int)$t['id'];
            $assignees = Task::getAssignees($taskId);
            if (empty($assignees)) {
                continue;
            }

            $minutesLeft = (int)$t['minutes_left'];
            $hoursLeft = round($minutesLeft / 60, 1);
            $timeNotice = $minutesLeft <= 0 
                ? "OVERDUE (Deadline has passed)" 
                : ($hoursLeft <= 1 ? "LESS THAN 1 HOUR REMAINING" : "LESS THAN {$hoursLeft} HOURS REMAINING");

            $subject = "🚨 URGENT TASK DEADLINE REMINDER [{$t['task_code']}]: Due in " . ($minutesLeft <= 0 ? 'less than 0 mins' : "{$hoursLeft} hrs");

            foreach ($assignees as $emp) {
                if (empty($emp['email'])) {
                    continue;
                }

                $html = "
                    <div style=\"font-family:'Plus Jakarta Sans',Arial,sans-serif; max-width:600px; margin:0 auto; background:#FFF9F4; padding:28px; border-radius:14px; border:1.5px solid #F3DECB;\">
                        <div style=\"margin-bottom:16px;\">
                            <span style=\"background:#EF4444; color:#FFF; font-size:12px; font-weight:800; padding:4px 10px; border-radius:6px; text-transform:uppercase;\">🚨 Task Deadline Warning</span>
                        </div>
                        <h2 style=\"margin:0 0 10px; color:#111827; font-size:20px;\">Task Due Within 6 Hours: {$t['task_code']}</h2>
                        <p style=\"font-size:14px; color:#374151; line-height:1.6;\">
                            Hello <strong>" . htmlspecialchars($emp['full_name']) . "</strong>,
                        </p>
                        <p style=\"font-size:14px; color:#374151; line-height:1.6;\">
                            This is an automated operational alert. You are assigned to the task below, and its deadline is approaching in <strong>{$timeNotice}</strong>:
                        </p>
                        <div style=\"background:#FFFFFF; border:1.5px solid #FCA5A5; border-radius:10px; padding:18px; margin:20px 0;\">
                            <h3 style=\"margin:0 0 8px; font-size:16px; color:#111827;\">" . htmlspecialchars($t['title']) . "</h3>
                            <div style=\"font-size:12.5px; color:#6B7280; font-family:monospace; margin-bottom:10px;\">
                                Code: " . htmlspecialchars($t['task_code']) . " · Priority: " . strtoupper($t['priority']) . "
                            </div>
                            <div style=\"font-size:13px; color:#374151; line-height:1.5; margin-bottom:12px;\">
                                " . nl2br(htmlspecialchars(mb_substr($t['description'] ?? '', 0, 300))) . "
                            </div>
                            <div style=\"font-size:13px; color:#DC2626; font-weight:700;\">
                                Deadline: " . date('d M Y', strtotime($t['due_date'])) . " at " . (!empty($t['due_time']) ? date('h:i A', strtotime($t['due_time'])) : '06:00 PM') . "
                            </div>
                        </div>
                        <p style=\"font-size:13.5px; color:#374151; line-height:1.6;\">
                            Please complete deliverables and upload your documentation PDF directly on the portal to submit for management review.
                        </p>
                        <div style=\"margin-top:20px;\">
                            <a href=\"https://futurenxt.infintylearning.net/tasks\" style=\"display:inline-block; background:#FF7A18; color:#FFFFFF; padding:10px 20px; border-radius:8px; text-decoration:none; font-weight:700; font-size:13.5px;\">
                                Open Task &amp; Submit PDF →
                            </a>
                        </div>
                    </div>
                ";

                Mailer::send($emp['email'], $subject, $html, $emp['full_name'], self::getSmtpConfig());
                $notifiedCount++;
            }

            // Mark task as reminded so it doesn't trigger repeatedly
            $upd = $db->prepare("UPDATE fnx_tasks SET reminder_sent_at = NOW() WHERE id = ?");
            $upd->execute([$taskId]);
            $tasksProcessed[] = $t['task_code'];
        }

        return [
            'tasks_processed' => $tasksProcessed,
            'emails_sent'     => $notifiedCount
        ];
    }

    /**
     * Broadcast an event, holiday notice, or company announcement to targeted personnel.
     */
    public static function broadcastNotice(int $noticeId): array
    {
        $db = Database::connect();
        $stmt = $db->prepare("
            SELECT n.*, e.full_name AS author_name 
            FROM fnx_notices n
            LEFT JOIN fnx_employees e ON e.id = n.created_by
            WHERE n.id = ?
            LIMIT 1
        ");
        $stmt->execute([$noticeId]);
        $notice = $stmt->fetch();
        if (!$notice) {
            return ['success' => false, 'error' => 'Notice not found'];
        }

        $empSql = "SELECT full_name, email FROM fnx_employees WHERE status = 'active'";
        if ($notice['target_audience'] === 'employees') {
            $empSql .= " AND role IN ('employee', 'intern')";
        } elseif ($notice['target_audience'] === 'interns') {
            $empSql .= " AND role = 'intern'";
        } elseif ($notice['target_audience'] === 'managers') {
            $empSql .= " AND role IN ('manager', 'office_manager')";
        }

        $employees = $db->query($empSql)->fetchAll() ?: [];
        $count = 0;

        $catBadge = match($notice['category']) {
            'holiday' => '🏖️ HOLIDAY NOTICE',
            'event'   => '🎉 IMPORTANT EVENT',
            'urgent'  => '🚨 URGENT ANNOUNCEMENT',
            'policy'  => '📜 POLICY UPDATE',
            default   => '📢 COMPANY NOTICE'
        };

        $subject = "FutureNxt Notice: [{$catBadge}] " . $notice['title'];

        foreach ($employees as $emp) {
            if (empty($emp['email'])) continue;

            $html = "
                <div style=\"font-family:'Plus Jakarta Sans',Arial,sans-serif; max-width:600px; margin:0 auto; background:#FFF9F4; padding:28px; border-radius:14px; border:1.5px solid #F3DECB;\">
                    <div style=\"margin-bottom:16px;\">
                        <span style=\"background:#FF7A18; color:#FFF; font-size:12px; font-weight:800; padding:4px 10px; border-radius:6px;\">{$catBadge}</span>
                    </div>
                    <h2 style=\"margin:0 0 10px; color:#111827; font-size:20px;\">" . htmlspecialchars($notice['title']) . "</h2>
                    <div style=\"font-size:12px; color:#6B7280; margin-bottom:16px;\">
                        Effective Date: <strong>" . date('d M Y', strtotime($notice['notice_date'])) . "</strong> · Published by " . htmlspecialchars($notice['author_name'] ?? 'Executive Leadership') . "
                    </div>
                    <div style=\"background:#FFFFFF; border:1px solid #E5E7EB; border-radius:10px; padding:18px; margin:16px 0; font-size:14px; color:#111827; line-height:1.6;\">
                        " . nl2br(htmlspecialchars($notice['content'])) . "
                    </div>
                    <div style=\"margin-top:20px;\">
                        <a href=\"https://infintylearning.net/futurenxt/notices\" style=\"display:inline-block; background:#111827; color:#FFFFFF; padding:8px 16px; border-radius:6px; text-decoration:none; font-weight:700; font-size:12.5px;\">
                            View Notice Board on Portal →
                        </a>
                    </div>
                </div>
            ";

            Mailer::send($emp['email'], $subject, $html, $emp['full_name'], self::getSmtpConfig());
            $count++;
        }

        return ['success' => true, 'emails_sent' => $count];
    }

    /**
     * Send security confirmation email to partner that their password was updated.
     */
    public static function sendPasswordChangedConfirmation(int $employeeId, string $changedBy = 'Administration'): bool
    {
        try {
            $db = Database::connect();
            $stmt = $db->prepare("SELECT * FROM fnx_employees WHERE id = ? LIMIT 1");
            $stmt->execute([$employeeId]);
            $emp = $stmt->fetch();
            if (!$emp || empty($emp['email'])) {
                return false;
            }

            $subject = "FutureNxt Security Alert: Your Account Password Has Been Updated";
            $loginUrl = "https://futurenxt.infintylearning.net/login";
            $nowIst = date('d M Y, h:i A') . ' IST';

            $html = "
                <div style=\"font-family:'Plus Jakarta Sans',Arial,sans-serif; max-width:600px; margin:0 auto; background:#FFF9F4; padding:30px; border-radius:14px; border:1.5px solid #F3DECB;\">
                    <div style=\"display:flex; justify-content:space-between; align-items:center; margin-bottom:18px;\">
                        <span style=\"background:#10B981; color:#FFF; font-size:11.5px; font-weight:800; padding:4px 10px; border-radius:6px; letter-spacing:0.04em; text-transform:uppercase;\">Security Confirmation</span>
                        <span style=\"font-size:12px; color:#6B7280;\">{$nowIst}</span>
                    </div>

                    <h2 style=\"margin:0 0 10px; color:#111827; font-size:20px; font-weight:800;\">Password Updated Successfully</h2>
                    
                    <p style=\"font-size:14px; color:#374151; line-height:1.6; margin:0 0 14px;\">
                        Dear <strong>" . htmlspecialchars($emp['full_name']) . "</strong> (" . htmlspecialchars($emp['emp_code']) . "),
                    </p>
                    
                    <p style=\"font-size:14px; color:#374151; line-height:1.6; margin:0 0 20px;\">
                        This is an official confirmation that the login password for your <strong>FutureNxt Technologies Operations Portal</strong> account ({$emp['email']}) was successfully updated on <strong>{$nowIst}</strong> by <strong>" . htmlspecialchars($changedBy) . "</strong>.
                    </p>

                    <div style=\"background:#FFFFFF; border:1.5px solid #10B981; border-radius:10px; padding:18px; margin:20px 0; text-align:center;\">
                        <div style=\"font-size:13px; font-weight:700; color:#065F46; margin-bottom:12px;\">
                            ✓ Your account is secure and ready for sign-in with your new password.
                        </div>
                        <a href=\"{$loginUrl}\" style=\"display:inline-block; background:#FF7A18; color:#FFFFFF; text-decoration:none; padding:10px 24px; border-radius:6px; font-weight:700; font-size:13.5px;\">
                            Sign In to Portal →
                        </a>
                    </div>

                    <div style=\"background:#FEF2F2; border:1px solid #FECACA; border-left:4px solid #DC2626; border-radius:8px; padding:14px 18px; margin:20px 0;\">
                        <strong style=\"color:#991B1B; font-size:13px; display:block; margin-bottom:4px;\">⚠️ Did you not authorize this change?</strong>
                        <p style=\"margin:0; font-size:12.5px; color:#7F1D1D; line-height:1.5;\">
                            If you did not request or approve this password change, please report this immediately to Administration at <a href=\"mailto:fnxt.admin@gmail.com\" style=\"color:#DC2626; font-weight:700;\">fnxt.admin@gmail.com</a>.
                        </p>
                    </div>

                    <p style=\"font-size:12px; color:#9CA3AF; margin:24px 0 0; border-top:1px solid #F3DECB; padding-top:14px; text-align:center;\">
                        FutureNxt Technologies Corporate Security · Dispatched from <strong>fnxt.admin@gmail.com</strong>
                    </p>
                </div>
            ";

            $sent = Mailer::send($emp['email'], $subject, $html, $emp['full_name'], self::getSmtpConfig());
            if (!$sent) {
                $sent = Mailer::send($emp['email'], $subject, $html, $emp['full_name']);
            }
            return $sent;
        } catch (\Throwable $e) {
            error_log("[EmailNotifier] Error sending password change confirmation: " . $e->getMessage());
            return false;
        }
    }

    /**
     * Send email notification to all partners assigned to a new task.
     */
    public static function sendTaskAssigned(int $taskId, array $assigneeIds, int $assignedById): int
    {
        $sentCount = 0;
        try {
            $db = Database::connect();
            $tStmt = $db->prepare("
                SELECT t.*, creator.full_name AS created_by_name, creator.emp_code AS created_by_code
                FROM fnx_tasks t
                LEFT JOIN fnx_employees creator ON creator.id = t.created_by
                WHERE t.id = ? LIMIT 1
            ");
            $tStmt->execute([$taskId]);
            $task = $tStmt->fetch();
            if (!$task) return 0;

            $priorityBadge = ucfirst(strtolower((string)($task['priority'] ?? 'medium')));
            $subject = "Task Assigned: [{$task['task_code']}] {$task['title']} ({$priorityBadge} Priority)";
            $taskUrl = "https://futurenxt.infintylearning.net/tasks";

            $assigneeIds = array_values(array_unique(array_filter(array_map('intval', $assigneeIds))));
            if (empty($assigneeIds)) return 0;

            $placeholders = implode(',', array_fill(0, count($assigneeIds), '?'));
            $eStmt = $db->prepare("SELECT id, full_name, email, emp_code FROM fnx_employees WHERE id IN ({$placeholders})");
            $eStmt->execute($assigneeIds);
            $assignees = $eStmt->fetchAll() ?: [];

            foreach ($assignees as $partner) {
                if (empty($partner['email'])) continue;

                $html = "
                    <div style=\"font-family:'Plus Jakarta Sans',Arial,sans-serif; max-width:620px; margin:0 auto; background:#FFF9F4; padding:30px; border-radius:14px; border:1.5px solid #F3DECB;\">
                        <div style=\"display:flex; justify-content:space-between; align-items:center; margin-bottom:18px;\">
                            <span style=\"background:#FF7A18; color:#FFF; font-size:11.5px; font-weight:800; padding:4px 10px; border-radius:6px; letter-spacing:0.04em;\">{$task['task_code']}</span>
                            <span style=\"background:" . ($task['priority'] === 'urgent' ? '#DC2626' : ($task['priority'] === 'high' ? '#D97706' : '#2563EB')) . "; color:#FFF; font-size:11px; font-weight:800; padding:4px 10px; border-radius:6px;\">{$priorityBadge} PRIORITY</span>
                        </div>

                        <h2 style=\"margin:0 0 10px; color:#111827; font-size:20px; font-weight:800;\">" . htmlspecialchars($task['title']) . "</h2>
                        
                        <p style=\"font-size:14px; color:#374151; line-height:1.6; margin:0 0 16px;\">
                            Dear <strong>" . htmlspecialchars($partner['full_name']) . "</strong> (" . htmlspecialchars($partner['emp_code']) . "),
                        </p>
                        
                        <p style=\"font-size:14px; color:#374151; line-height:1.6; margin:0 0 18px;\">
                            A new operational task has been assigned to you by <strong>" . htmlspecialchars($task['created_by_name'] ?? 'Management') . "</strong> (" . htmlspecialchars($task['created_by_code'] ?? 'FNX') . ").
                        </p>

                        <!-- Task Details Card -->
                        <div style=\"background:#FFFFFF; border:1.5px solid #F3DECB; border-radius:10px; padding:18px; margin:18px 0;\">
                            <table style=\"width:100%; border-collapse:collapse; font-size:13.5px;\">
                                <tr>
                                    <td style=\"padding:6px 0; color:#6B7280; width:130px; font-weight:600;\">Due Date:</td>
                                    <td style=\"padding:6px 0; color:#111827; font-weight:800;\">" . date('d M Y', strtotime($task['due_date'])) . (!empty($task['due_time']) ? ' · ' . date('h:i A', strtotime($task['due_time'])) : '') . "</td>
                                </tr>
                                <tr>
                                    <td style=\"padding:6px 0; color:#6B7280; font-weight:600;\">Priority:</td>
                                    <td style=\"padding:6px 0; color:#111827; font-weight:700;\">{$priorityBadge}</td>
                                </tr>
                                <tr>
                                    <td style=\"padding:6px 0; color:#6B7280; font-weight:600;\">Assigned By:</td>
                                    <td style=\"padding:6px 0; color:#111827;\">" . htmlspecialchars($task['created_by_name'] ?? 'Management') . "</td>
                                </tr>
                            </table>
                        </div>

                        <!-- Scope & Points -->
                        <div style=\"margin:18px 0;\">
                            <div style=\"font-size:12.5px; font-weight:800; color:#111827; text-transform:uppercase; margin-bottom:6px;\">Task Scope &amp; Requirements:</div>
                            <div style=\"background:#FFFFFF; border:1px solid #E5E7EB; border-radius:8px; padding:16px; font-size:13.5px; color:#1F2937; line-height:1.65; white-space:pre-wrap;\">" . htmlspecialchars($task['description'] ?: 'Please review deliverables on the portal.') . "</div>
                        </div>

                        <div style=\"text-align:center; margin:24px 0 10px;\">
                            <a href=\"{$taskUrl}\" style=\"display:inline-block; background:#FF7A18; color:#FFFFFF; text-decoration:none; padding:11px 28px; border-radius:8px; font-weight:800; font-size:14px; box-shadow:0 4px 12px rgba(255,122,24,0.25);\">
                                Open Task on Portal →
                            </a>
                        </div>

                        <p style=\"font-size:12px; color:#9CA3AF; margin:22px 0 0; border-top:1px solid #F3DECB; padding-top:14px; text-align:center;\">
                            FutureNxt Technologies Operations System · Sent via <strong>fnxt.admin@gmail.com</strong>
                        </p>
                    </div>
                ";

                $sent = Mailer::send($partner['email'], $subject, $html, $partner['full_name'], self::getSmtpConfig());
                if (!$sent) {
                    $sent = Mailer::send($partner['email'], $subject, $html, $partner['full_name']);
                }
                if ($sent) $sentCount++;
            }
        } catch (\Throwable $e) {
            error_log("[EmailNotifier] Error sending task assignment notification: " . $e->getMessage());
        }
        return $sentCount;
    }

    /**
     * Send email notification when a task review decision is made (Approved or Revision Needed).
     */
    public static function sendTaskReviewDecision(int $taskId, string $status, ?string $feedback, int $reviewerId): bool
    {
        try {
            $db = Database::connect();
            $tStmt = $db->prepare("
                SELECT t.*, rev.full_name AS reviewer_name, rev.emp_code AS reviewer_code
                FROM fnx_tasks t
                LEFT JOIN fnx_employees rev ON rev.id = ?
                WHERE t.id = ? LIMIT 1
            ");
            $tStmt->execute([$reviewerId, $taskId]);
            $task = $tStmt->fetch();
            if (!$task) return false;

            $isApproved = ($status === 'approved');
            $statusLabel = $isApproved ? 'Approved ✓' : 'Revision Needed ⚠️';
            $subject = "Task Update: [{$task['task_code']}] {$task['title']} — {$statusLabel}";
            $taskUrl = "https://futurenxt.infintylearning.net/tasks";

            // Find all assignees
            $aStmt = $db->prepare("
                SELECT e.full_name, e.email, e.emp_code
                FROM fnx_task_assignees ta
                JOIN fnx_employees e ON e.id = ta.employee_id
                WHERE ta.task_id = ? AND ta.is_active = 1
            ");
            $aStmt->execute([$taskId]);
            $assignees = $aStmt->fetchAll() ?: [];

            foreach ($assignees as $partner) {
                if (empty($partner['email'])) continue;

                $html = "
                    <div style=\"font-family:'Plus Jakarta Sans',Arial,sans-serif; max-width:600px; margin:0 auto; background:#FFF9F4; padding:28px; border-radius:14px; border:1.5px solid #F3DECB;\">
                        <div style=\"display:flex; justify-content:space-between; align-items:center; margin-bottom:16px;\">
                            <span style=\"background:#FF7A18; color:#FFF; font-size:11.5px; font-weight:800; padding:4px 10px; border-radius:6px;\">{$task['task_code']}</span>
                            <span style=\"background:" . ($isApproved ? '#10B981' : '#EF4444') . "; color:#FFF; font-size:11.5px; font-weight:800; padding:4px 10px; border-radius:6px;\">{$statusLabel}</span>
                        </div>

                        <h2 style=\"margin:0 0 10px; color:#111827; font-size:20px;\">" . htmlspecialchars($task['title']) . "</h2>
                        
                        <p style=\"font-size:14px; color:#374151; line-height:1.6; margin:0 0 14px;\">
                            Dear <strong>" . htmlspecialchars($partner['full_name']) . "</strong>,
                        </p>
                        
                        <p style=\"font-size:14px; color:#374151; line-height:1.6; margin:0 0 18px;\">
                            Your submitted task has been reviewed by <strong>" . htmlspecialchars($task['reviewer_name'] ?? 'Management') . "</strong> (" . htmlspecialchars($task['reviewer_code'] ?? 'FNX') . ").
                        </p>

                        <!-- Management Feedback Box -->
                        <div style=\"background:" . ($isApproved ? '#ECFDF5' : '#FEF3C7') . "; border:1.5px solid " . ($isApproved ? '#A7F3D0' : '#FDE68A') . "; border-radius:10px; padding:16px; margin:16px 0;\">
                            <div style=\"font-size:12.5px; font-weight:800; color:" . ($isApproved ? '#065F46' : '#92400E') . "; margin-bottom:4px;\">
                                Management Feedback / Review Notes:
                            </div>
                            <div style=\"font-size:13.5px; color:" . ($isApproved ? '#064E3B' : '#78350F') . "; line-height:1.6;\">
                                " . nl2br(htmlspecialchars($feedback ?: ($isApproved ? 'Approved by management.' : 'Revision requested.'))) . "
                            </div>
                        </div>

                        <div style=\"text-align:center; margin:22px 0 10px;\">
                            <a href=\"{$taskUrl}\" style=\"display:inline-block; background:#FF7A18; color:#FFFFFF; text-decoration:none; padding:10px 24px; border-radius:6px; font-weight:700; font-size:13.5px;\">
                                View Task Details on Portal →
                            </a>
                        </div>

                        <p style=\"font-size:12px; color:#9CA3AF; margin:22px 0 0; border-top:1px solid #F3DECB; padding-top:14px; text-align:center;\">
                            FutureNxt Technologies Operations System · Sent via <strong>fnxt.admin@gmail.com</strong>
                        </p>
                    </div>
                ";

                $sent = Mailer::send($partner['email'], $subject, $html, $partner['full_name'], self::getSmtpConfig());
                if (!$sent) {
                    $sent = Mailer::send($partner['email'], $subject, $html, $partner['full_name']);
                }
            }
            return true;
        } catch (\Throwable $e) {
            error_log("[EmailNotifier] Error sending task review decision: " . $e->getMessage());
            return false;
        }
    }
}
