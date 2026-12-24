<?php
declare(strict_types=1);

use App\Auth;
use App\Helper;
use App\SeasonBadges;
use App\Session;
use App\Uploader;

$schoolId = Auth::requireSchoolAdmin();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!Session::verifyCsrf($_POST['csrf'] ?? null)) {
        Session::flash('error', 'Security token expired.');
        Helper::redirect('/school/badges');
    }
    $act = (string)($_POST['action'] ?? '');
    if ($act === 'upload_badge') {
        $title = trim((string)($_POST['title'] ?? ''));
        $desc  = trim((string)($_POST['description'] ?? ''));
        $minPts = max(0, (int)($_POST['min_points'] ?? 0));
        $minQ   = max(0, (int)($_POST['min_quizzes'] ?? 0));
        if ($title === '') {
            Session::flash('error', 'Please enter a badge title.');
            Helper::redirect('/school/badges');
        }
        try {
            $imgUrl = !empty($_FILES['badge_image']['tmp_name'])
                ? Uploader::image($_FILES['badge_image'], 'badges')
                : null;
            if (!$imgUrl) {
                Session::flash('error', 'Please upload a valid badge image (PNG, JPG, WEBP, or GIF).');
                Helper::redirect('/school/badges');
            }
            SeasonBadges::saveCustomBadge($schoolId, $title, $desc, $imgUrl, $minPts, $minQ);
            Session::flash('success', 'Badge "' . $title . '" uploaded and published!');
        } catch (\Throwable $e) {
            Session::flash('error', 'Upload failed: ' . $e->getMessage());
        }
        Helper::redirect('/school/badges');
    } elseif ($act === 'delete_badge') {
        $badgeId = (int)($_POST['badge_id'] ?? 0);
        if ($badgeId > 0) {
            SeasonBadges::deleteCustomBadge($badgeId, $schoolId);
            Session::flash('success', 'Custom badge deleted.');
        }
        Helper::redirect('/school/badges');
    }
}

$customBadges = SeasonBadges::getCustomBadges($schoolId);
$flashSuccess = Session::flash('success');
$flashError   = Session::flash('error');

$pageTitle = 'Badges & Rewards — Admin';
require \App\Helper::view('layouts/header.php');
?>
<div class="admin-shell">
    <?php require \App\Helper::view('school/_sidebar.php'); ?>
    <div>
        <div class="dashboard-header" style="align-items:center; flex-wrap:wrap; gap:12px;">
            <div>
                <span class="kicker">🏅 BADGES &amp; REWARDS</span>
                <h1 style="margin:2px 0 0;">Season &amp; Custom Badges</h1>
                <p class="muted" style="margin:4px 0 0;">Upload custom badge designs and set points or quiz unlock criteria for students.</p>
            </div>
            <a href="/school/students?status=active" class="btn btn-sm btn-outline-primary">👩‍🎓 View Student Badges →</a>
        </div>

        <?php if (!empty($flashSuccess)): ?>
            <div class="alert alert-success"><?= Helper::e($flashSuccess) ?></div>
        <?php endif; ?>
        <?php if (!empty($flashError)): ?>
            <div class="alert alert-danger"><?= Helper::e($flashError) ?></div>
        <?php endif; ?>

        <!-- UPLOAD NEW BADGE -->
        <div class="card" style="padding:20px; margin-bottom:22px;">
            <h3 style="margin:0 0 12px; font-size:16px;">➕ Upload New Badge Design</h3>
            <form method="post" enctype="multipart/form-data" style="display:grid; grid-template-columns:repeat(auto-fit, minmax(190px, 1fr)); gap:12px; align-items:end;">
                <input type="hidden" name="csrf" value="<?= Helper::e(Session::csrfToken()) ?>">
                <input type="hidden" name="action" value="upload_badge">
                <div>
                    <label class="label" style="font-size:12px;">Badge Title *</label>
                    <input type="text" name="title" class="form-control" required placeholder="e.g. Winter Champion">
                </div>
                <div>
                    <label class="label" style="font-size:12px;">Description</label>
                    <input type="text" name="description" class="form-control" placeholder="e.g. Score 300+ season points">
                </div>
                <div>
                    <label class="label" style="font-size:12px;">Min Season Points</label>
                    <input type="number" name="min_points" class="form-control" min="0" value="0">
                </div>
                <div>
                    <label class="label" style="font-size:12px;">Min Quizzes Played</label>
                    <input type="number" name="min_quizzes" class="form-control" min="0" value="1">
                </div>
                <div>
                    <label class="label" style="font-size:12px;">Badge Image (PNG / JPG / WEBP) *</label>
                    <input type="file" name="badge_image" class="form-control" accept="image/png,image/jpeg,image/webp,image/gif" required>
                </div>
                <div>
                    <button type="submit" class="btn btn-primary" style="width:100%;">Upload Badge</button>
                </div>
            </form>
        </div>

        <!-- CUSTOM UPLOADED BADGES -->
        <div class="card" style="padding:20px; margin-bottom:22px;">
            <h3 style="margin:0 0 12px; font-size:16px;">🎨 Uploaded Custom Badges (<?= count($customBadges) ?>)</h3>
            <?php if (empty($customBadges)): ?>
                <p class="muted" style="margin:0; font-size:13px;">No custom badges uploaded yet. Use the form above when your designs are ready.</p>
            <?php else: ?>
                <div style="display:grid; grid-template-columns:repeat(auto-fill, minmax(220px, 1fr)); gap:12px;">
                    <?php foreach ($customBadges as $cb): ?>
                        <div style="display:flex; align-items:center; gap:12px; padding:12px; background:var(--surface-0); border:1px solid var(--il-border); border-radius:12px;">
                            <img src="<?= Helper::e((string)$cb['image_url']) ?>" alt="<?= Helper::e((string)$cb['title']) ?>" style="width:52px; height:52px; object-fit:contain; border-radius:8px; flex-shrink:0;">
                            <div style="min-width:0; flex:1;">
                                <div style="font-weight:800; font-size:13.5px;"><?= Helper::e((string)$cb['title']) ?></div>
                                <?php if (!empty($cb['description'])): ?>
                                    <div class="muted" style="font-size:11.5px;"><?= Helper::e((string)$cb['description']) ?></div>
                                <?php endif; ?>
                                <div style="font-size:11px; color:var(--il-primary); font-weight:700; margin-top:3px;">
                                    Unlock: <?= (int)$cb['min_quizzes'] ?> quiz · <?= (int)$cb['min_points'] ?> pts
                                </div>
                                <form method="post" style="margin:6px 0 0;" onsubmit="return confirm('Delete this custom badge?');">
                                    <input type="hidden" name="csrf" value="<?= Helper::e(Session::csrfToken()) ?>">
                                    <input type="hidden" name="action" value="delete_badge">
                                    <input type="hidden" name="badge_id" value="<?= (int)$cb['id'] ?>">
                                    <button type="submit" class="btn btn-xs btn-outline-danger" style="font-size:10.5px; padding:2px 8px;">Delete</button>
                                </form>
                            </div>
                        </div>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </div>

        <!-- BUILT-IN SEASON & MILESTONE BADGES -->
        <div class="card" style="padding:20px;">
            <h3 style="margin:0 0 12px; font-size:16px;">🏆 Built-in Season &amp; Milestone Badges</h3>
            <div style="display:grid; grid-template-columns:repeat(auto-fill, minmax(210px, 1fr)); gap:12px;">
                <?php foreach ([1 => 'Diamond · Rank 1', 2 => 'Ruby · Rank 2', 3 => 'Emerald · Rank 3'] as $rk => $rkLabel): ?>
                    <div style="display:flex; align-items:center; gap:10px; padding:12px; background:var(--surface-0); border:1px solid var(--il-border); border-radius:12px;">
                        <?= SeasonBadges::renderBadgeSvg('rank_' . $rk, (int)date('Y'), 48) ?>
                        <div>
                            <div style="font-weight:800; font-size:13px;"><?= $rkLabel ?></div>
                            <div class="muted" style="font-size:11.5px;">Awarded to #<?= $rk ?> at season end</div>
                        </div>
                    </div>
                <?php endforeach; ?>
                <?php foreach (SeasonBadges::MILESTONES as $mk => $mm): ?>
                    <div style="display:flex; align-items:center; gap:10px; padding:12px; background:var(--surface-0); border:1px solid var(--il-border); border-radius:12px;">
                        <?= SeasonBadges::renderBadgeSvg($mk, null, 44) ?>
                        <div>
                            <div style="font-weight:800; font-size:13px;"><?= Helper::e($mm['title']) ?></div>
                            <div class="muted" style="font-size:11.5px;"><?= Helper::e($mm['desc']) ?></div>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>
        </div>
    </div>
</div>
<?php require \App\Helper::view('layouts/footer.php'); ?>
