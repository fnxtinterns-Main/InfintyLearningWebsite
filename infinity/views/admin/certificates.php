<?php
use App\Auth;
use App\Certificate;
use App\Helper;
use App\Database;

Auth::requireLogin();
if (Auth::role() !== 'admin') { http_response_code(403); exit('Forbidden'); }

$isSuper = Auth::isSuperAdmin();
$scopeSchoolId = $isSuper ? -1 : Auth::schoolId();
$isQuizWizCerts = (!$isSuper && \App\School::isQuizWiz((int)$scopeSchoolId));

$type = $_GET['type'] ?? '';
$q    = trim($_GET['q'] ?? '');

$certs = Certificate::listForAdmin($scopeSchoolId, $type ?: null, $q ?: null, 300);
if ($isQuizWizCerts) {
    $certs = array_values(array_filter($certs, static function ($c) {
        if (($c['certificate_type'] ?? 'participant') !== 'participant') return true;
        $m = json_decode((string)($c['metadata'] ?? '{}'), true) ?: [];
        return !empty($m['rank']) && $m['rank'] !== 'Participant';
    }));
}

$counts = ['total' => count($certs), 'winner' => 0, 'runner_up' => 0, 'third' => 0, 'participant' => 0];
foreach ($certs as $c) {
    $t = $c['certificate_type'] ?? 'participant';
    $m = json_decode((string)($c['metadata'] ?? '{}'), true) ?: [];
    if ($t === 'participant' && !empty($m['rank']) && $m['rank'] !== 'Participant') {
        $counts['third']++;
    } elseif (isset($counts[$t])) {
        $counts[$t]++;
    }
}

$pageTitle = 'Certificates — ' . ($isSuper ? 'Admin' : 'School Admin');
require \App\Helper::view('layouts/header.php');
?>
<div class="admin-shell">
    <?php
    if ($isSuper) require \App\Helper::view('admin/_sidebar.php');
    else         require \App\Helper::view('school/_sidebar.php');
    ?>
    <div>
        <div class="flex between" style="align-items:flex-start;flex-wrap:wrap;gap:.5rem">
            <div>
                <h1>Certificates</h1>
                <p class="muted">
                    <?php if ($isSuper): ?>
                        Every certificate issued across all schools.
                    <?php else: ?>
                        Certificates earned by your school's students.
                    <?php endif; ?>
                </p>
            </div>
        </div>

        <div class="grid grid-4 mt-3">
            <div class="stat"><span class="ico">📜</span><span class="n"><?= (int)$counts['total'] ?></span><span class="l">Total<?= $isQuizWizCerts ? ' Ranked' : '' ?></span></div>
            <div class="stat" style="border-left:4px solid #16A34A"><span class="ico">🏆</span><span class="n"><?= (int)$counts['winner'] ?></span><span class="l">1st Place</span></div>
            <div class="stat" style="border-left:4px solid #2563EB"><span class="ico">🥈</span><span class="n"><?= (int)$counts['runner_up'] ?></span><span class="l">2nd Place</span></div>
            <?php if ($isQuizWizCerts): ?>
                <div class="stat" style="border-left:4px solid #D97706"><span class="ico">🥉</span><span class="n"><?= (int)$counts['third'] ?></span><span class="l">3rd Place</span></div>
            <?php else: ?>
                <div class="stat" style="border-left:4px solid #FF7A18"><span class="ico">🎓</span><span class="n"><?= (int)$counts['participant'] ?></span><span class="l">Participation</span></div>
            <?php endif; ?>
        </div>

        <div class="filters mt-3">
            <a href="?type=" class="<?= $type === '' ? 'active' : '' ?>">All<?= $isQuizWizCerts ? ' ranked' : ' types' ?></a>
            <a href="?type=winner" class="<?= $type === 'winner' ? 'active' : '' ?>">🏆 Winner</a>
            <a href="?type=runner_up" class="<?= $type === 'runner_up' ? 'active' : '' ?>">🥈 Runner-up</a>
            <?php if (!$isQuizWizCerts): ?>
                <a href="?type=participant" class="<?= $type === 'participant' ? 'active' : '' ?>">🎓 Participation</a>
            <?php endif; ?>
        </div>

        <form method="get" class="flex mb-3" style="max-width:420px">
            <?php if ($type): ?><input type="hidden" name="type" value="<?= Helper::e($type) ?>"><?php endif; ?>
            <input type="text" name="q" placeholder="Search by student, email or title…"
                   value="<?= Helper::e($q) ?>"
                   style="flex:1;padding:.65rem .9rem;border:1.5px solid var(--il-border);border-radius:10px">
            <button class="btn btn-primary">Search</button>
            <?php if ($type || $q): ?>
                <a href="/<?= $isSuper ? 'admin' : 'school' ?>/certificates" class="btn btn-ghost">Clear</a>
            <?php endif; ?>
        </form>

        <?php if (!$certs): ?>
            <div class="card text-center mt-3">
                <p class="muted">No certificates found matching your filters.</p>
            </div>
        <?php else: ?>
            <div class="table-wrap">
                <table class="data">
                    <thead>
                        <tr>
                            <th>#</th>
                            <th>Student</th>
                            <?php if ($isSuper): ?><th>School</th><?php endif; ?>
                            <th>Certificate</th>
                            <th>Type</th>
                            <th>Issued</th>
                            <th>Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                    <?php foreach ($certs as $c):
                        $meta = Certificate::typeMeta($c['certificate_type'] ?? 'participant');
                        $meta2 = json_decode($c['metadata'] ?? '{}', true) ?: [];
                    ?>
                        <tr>
                            <td><?= (int)$c['id'] ?></td>
                            <td>
                                <div class="flex">
                                    <?php if (!empty($c['profile_image'])): ?>
                                        <img class="avatar" src="<?= Helper::e($c['profile_image']) ?>" alt="">
                                    <?php else: ?>
                                        <span class="avatar avatar-initial" data-role="student">
                                            <?= Helper::e(mb_strtoupper(mb_substr($c['student_name'] ?: $c['student_email'], 0, 1))) ?>
                                        </span>
                                    <?php endif; ?>
                                    <div>
                                        <strong><?= Helper::e($c['student_name'] ?: '—') ?></strong>
                                        <div class="muted" style="font-size:.78rem"><?= Helper::e($c['student_email']) ?></div>
                                    </div>
                                </div>
                            </td>
                            <?php if ($isSuper): ?>
                                <td><?= Helper::e($c['school_name'] ?: '—') ?></td>
                            <?php endif; ?>
                            <td>
                                <strong><?= Helper::e($c['title']) ?></strong>
                                <?php if (!empty($meta2['event_title'])): ?>
                                    <div class="muted" style="font-size:.78rem"><?= Helper::e($meta2['event_title']) ?></div>
                                <?php endif; ?>
                                <?php if (!empty($meta2['rank'])): ?>
                                    <div class="muted" style="font-size:.78rem">🏅 <?= Helper::e($meta2['rank']) ?></div>
                                <?php endif; ?>
                            </td>
                            <td>
                                <?php if (!empty($meta2['rank']) && $meta2['rank'] !== 'Participant'): ?>
                                    <span class="badge badge-<?= $meta['badge'] === 'muted' ? 'warning' : $meta['badge'] ?>"><?= Helper::e($meta2['rank']) ?></span>
                                <?php else: ?>
                                    <span class="badge badge-<?= $meta['badge'] ?>"><?= $meta['label'] ?></span>
                                <?php endif; ?>
                            </td>
                            <td><?= date('d M Y', strtotime($c['issued_at'])) ?></td>
                            <td>
                                <a class="btn btn-ghost btn-sm" href="/cert-download.php?id=<?= (int)$c['id'] ?>">
                                    ⬇ Download
                                </a>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </div>
</div>
<?php require \App\Helper::view('layouts/footer.php'); ?>