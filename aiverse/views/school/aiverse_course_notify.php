<?php
declare(strict_types=1);

use App\{Auth, Aiverse, Certificate, Database, Helper, Mailer, Notification, Session};

Session::start();
Auth::requireRole('admin');
$user = Auth::user();
$schoolId = !empty($user['school_id']) ? (int)$user['school_id'] : 0;

if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !Session::verifyCsrf($_POST['csrf'] ?? null)) {
    Session::flash('error', 'Invalid request.');
    Helper::redirect('/school/courses');
}

$courseId = (int)($_POST['course_id'] ?? 0);
$action = $_POST['action'] ?? '';
$course = Aiverse::getCourse($courseId);
if (!$course || (Auth::isSchoolAdmin() && (int)($course['school_id'] ?? 0) !== $schoolId)) {
    Session::flash('error', 'Course not found or access denied.');
    Helper::redirect('/school/courses');
}

$db = Database::connect();

if ($action === 'notify_live') {
    $st = $db->prepare("
        SELECT u.id, u.email, COALESCE(s.full_name, u.email) AS name
        FROM aiverse_enrollments e
        JOIN users u ON u.id = e.student_user_id
        LEFT JOIN students s ON s.user_id = u.id
        WHERE e.course_id = ?
    ");
    $st->execute([$courseId]);
    $players = $st->fetchAll();

    if (empty($players)) {
        Session::flash('warning', 'No enrolled players to notify yet.');
        Helper::redirect('/school/courses');
    }

    $liveLabel = !empty($course['quiz_live_at']) && strtotime($course['quiz_live_at']) > time()
        ? 'goes live on ' . date('d M Y, h:i A', strtotime($course['quiz_live_at']))
        : 'is LIVE now!';
    $title = '⚡ QuizWiz Alert: ' . $course['title'];
    $body = "{$course['title']} {$liveLabel} Head to your dashboard to compete!";

    Notification::pushMany(array_map('intval', array_column($players, 'id')), 'quizwiz.live', $title, $body, '/dashboard');
    @set_time_limit(120);
    $emailed = 0;
    foreach ($players as $p) {
        if (empty($p['email'])) continue;
        try {
            Mailer::send($p['email'], $title, "<p>Hi " . Helper::e($p['name']) . ",</p><p>" . Helper::e($body) . "</p><p><a href='https://infintylearning.net/dashboard'>Open QuizWiz Dashboard →</a></p>");
            $emailed++;
        } catch (\Throwable $e) {
            error_log('QuizWiz notify mail failed: ' . $e->getMessage());
        }
    }
    Session::flash('success', 'Notified ' . count($players) . " enrolled player(s) ({$emailed} emailed).");
    Helper::redirect('/school/courses');
}

if ($action === 'award_top3') {
    $lb = $db->prepare("
        SELECT sub.student_user_id,
               COALESCE(st.full_name, u.email) AS student_name,
               ROUND(SUM(COALESCE(sub.score_obtained, 0)), 1) AS total_score,
               MAX(DATE(sub.submitted_at)) AS last_play_date
        FROM assessment_submissions sub
        JOIN academic_assessments aa ON aa.id = sub.assessment_id
        JOIN users u ON u.id = sub.student_user_id
        LEFT JOIN students st ON st.user_id = sub.student_user_id
        WHERE aa.course_id = ? AND sub.status IN ('submitted','evaluated','late')
        GROUP BY sub.student_user_id, student_name
        ORDER BY total_score DESC, MIN(sub.submitted_at) ASC
    ");
    $lb->execute([$courseId]);
    $participants = $lb->fetchAll();

    if (empty($participants)) {
        Session::flash('warning', 'No completed quiz submissions found for this course yet.');
        Helper::redirect('/school/courses');
    }

    $latestPlayDate = max(array_column($participants, 'last_play_date'));
    $unlockAt = strtotime($latestPlayDate . ' +1 day 09:00:00');
    if (!empty($course['quiz_live_at'])) {
        $liveNextDay = strtotime(date('Y-m-d', strtotime((string)$course['quiz_live_at'])) . ' +1 day 09:00:00');
        if ($liveNextDay > $unlockAt) {
            $unlockAt = $liveNextDay;
        }
    }
    if (time() < $unlockAt) {
        Session::flash('error', '🔒 Top-3 certificates are locked until ' . date('d M Y, h:i A', $unlockAt) . ' (9:00 AM next day) so all 6 AM – 11 PM slots finish fairly.');
        Helper::redirect('/school/courses');
    }

    $ranks = ['1st Place (Winner)', '2nd Place (Runner-up)', '3rd Place'];
    $types = ['winner', 'runner_up', 'participant'];
    $issuedPodium = 0;
    $issuedPart   = 0;
    foreach ($participants as $idx => $w) {
        $uid = (int)$w['student_user_id'];
        $name = $w['student_name'] ?: 'Participant';
        if ($idx < 3) {
            $rankLabel = $ranks[$idx];
            if (!Certificate::hasCourseCertificate($uid, $course['title'], $rankLabel)) {
                try {
                    Certificate::generate($uid, $name, $types[$idx], $course['title'], 'QuizWiz Competition', $rankLabel);
                    Notification::push(
                        $uid,
                        'certificate.issued',
                        '🏆 QuizWiz Certificate Awarded!',
                        "Congratulations! You earned {$rankLabel} in {$course['title']}.",
                        '/my-certificates'
                    );
                    $issuedPodium++;
                } catch (\Throwable $e) {
                    error_log('QuizWiz podium cert failed: ' . $e->getMessage());
                }
            }
        }
        if (!Certificate::hasCourseCertificate($uid, $course['title'], 'Participant')) {
            try {
                Certificate::generate($uid, $name, 'participant', $course['title'], 'QuizWiz Competition', 'Participant');
                Notification::push(
                    $uid,
                    'certificate.issued',
                    '🎓 Certificate of Participation Awarded!',
                    "Thank you for participating in {$course['title']}! Your certificate is ready.",
                    '/my-certificates'
                );
                $issuedPart++;
            } catch (\Throwable $e) {
                error_log('QuizWiz participation cert failed: ' . $e->getMessage());
            }
        }
    }
    Session::flash('success', "Issued {$issuedPodium} Top-3 certificate(s) and {$issuedPart} participation certificate(s) for {$course['title']}!");
    Helper::redirect('/school/courses');
}

Helper::redirect('/school/courses');
