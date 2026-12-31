<?php
use App\Auth;
use App\Helper;
use App\Aiverse;
use App\Database;
use App\Session;
use App\School;

$user = Auth::user();
$schoolId = !empty($user['school_id']) ? (int)$user['school_id'] : null;
if ($user && !School::isQuizWiz($schoolId) && !Auth::isSuperAdmin()) {
    Session::flash('error', 'Course Store is only available inside the QuizWiz portal.');
    Helper::redirect('/dashboard');
}

$db = Database::connect();
$qwSchoolId = $schoolId;
if (!$qwSchoolId) {
    $qwSchoolId = (int)$db->query("SELECT id FROM schools WHERE UPPER(name) LIKE '%QUIZWIZ%' OR UPPER(code) = 'QUIZWIZ' LIMIT 1")->fetchColumn();
}

$courses = Aiverse::getCourses('all', $qwSchoolId ?: 0, false, false);
$todayDate = date('Y-m-d');
$courses = array_values(array_filter($courses, static function ($c) use ($todayDate) {
    $st = (string)($c['status'] ?? '');
    if (!in_array($st, ['published', 'archived'], true)) return false;
    return empty($c['active_until']) || $c['active_until'] >= $todayDate;
}));

$aiqcHier     = \App\AiqcCourseManager::ensureHierarchy($db);
$aiqcParent   = $aiqcHier['parent'];
$aiqcChildren = $aiqcHier['children'];
$aiqcPromo    = \App\AiqcCourseManager::getPromoStatus($db);
$aiqcOverview = $user ? \App\AiqcCourseManager::getStudentAiqcOverview($db, (int)$user['id']) : null;
$hasAnnual    = $aiqcOverview ? (bool)$aiqcOverview['has_annual'] : false;
$ownedMonthlyId = $aiqcOverview ? $aiqcOverview['owned_monthly_id'] : null;

$aiqcIds = array_merge([(int)$aiqcParent['id']], array_map(static fn(array $c): int => (int)$c['id'], $aiqcChildren));
$courses = array_values(array_filter($courses, static fn(array $c): bool => !in_array((int)$c['id'], $aiqcIds, true)));
$enrolledIds = [];
$enrolledSlotMap = [];
if ($user) {
    try {
        $st = $db->prepare("SELECT course_id, batch_slot FROM aiverse_enrollments WHERE student_user_id = ? AND status != 'cancelled'");
        $st->execute([(int)$user['id']]);
        foreach ($st->fetchAll() as $er) {
            $ecid = (int)$er['course_id'];
            $enrolledIds[] = $ecid;
            $enrolledSlotMap[$ecid] = (string)($er['batch_slot'] ?? '');
        }
    } catch (\Throwable $e) {}
}
$flashSuccess = Session::flash('success');
$flashError   = Session::flash('error');

$pageTitle = 'QuizWiz Store — Infinity Learning';
$focusCourseId = (int)($_GET['course'] ?? 0);
if ($focusCourseId > 0) {
    foreach ($courses as $fc) {
        if ((int)$fc['id'] === $focusCourseId) {
            $pageTitle = $fc['title'] . ' — QuizWiz Competition';
            $ogTitle = '🏆 Join QUIZWIZ: ' . $fc['title'];
            $prizeLine = !empty($fc['prize_info']) ? ' Prizes: ' . $fc['prize_info'] . '.' : '';
            $ogDescription = 'To play & compete in the QUIZWIZ competition, register and enroll now!' . $prizeLine . ' ' . ($fc['tagline'] ?: '');
            $ogUrl = Helper::quizWizUrl('/?course=' . $focusCourseId);
            if (!empty($fc['thumbnail_url'])) {
                $ogImage = Helper::quizWizUrl($fc['thumbnail_url']);
            }
            break;
        }
    }
}
require \App\Helper::view('layouts/header.php');
?>
<style>
.qw-hero {
    position: relative;
    padding: clamp(32px, 4vw, 48px) clamp(24px, 4.5vw, 56px);
    border-radius: 18px;
    margin-top: 20px;
    background-color: #F5E8D7;
    background-image:
        radial-gradient(circle at 85% 20%, rgba(255,133,51,0.16), transparent 48%),
        linear-gradient(135deg, rgba(245,232,215,0.92) 0%, rgba(230,208,184,0.88) 100%),
        url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' width='240' height='120' viewBox='0 0 240 120'%3E%3Cpath d='M0 14 Q60 9 120 15 T240 13 M0 38 Q70 44 140 36 T240 40 M0 64 Q55 59 115 66 T240 62 M0 90 Q80 96 160 88 T240 92 M0 112 Q65 107 130 113 T240 110' fill='none' stroke='%23C49A76' stroke-width='1.5' stroke-opacity='0.28'/%3E%3C/svg%3E");
    background-size: auto, auto, 240px 120px;
    border: 1.5px solid #C49A76;
    box-shadow: 0 10px 28px rgba(44,29,18,0.08);
    color: #5A4232;
}
.qw-hero-badge {
    background: #FFF3E6;
    color: #A66B3D;
    border: 1px solid rgba(196,154,118,0.45);
    font-weight: 800;
    letter-spacing: 0.06em;
    padding: 5px 12px;
    margin-bottom: 12px;
    display: inline-block;
    border-radius: 999px;
    font-size: 12px;
}
.qw-hero h1 {
    margin: 0 0 10px;
    font-size: clamp(28px, 4vw, 40px);
    line-height: 1.15;
    font-weight: 800;
    color: #2C1D12;
}
.qw-hero-sub {
    margin: 0 0 18px;
    color: #5A4232;
    font-size: 15.5px;
    line-height: 1.55;
}
.qw-hero-pills {
    display: flex;
    gap: 10px;
    flex-wrap: wrap;
    font-size: 12.5px;
}
.qw-hero-pill {
    background: #FFF3E6;
    color: #A66B3D;
    border: 1px solid rgba(196,154,118,0.45);
    padding: 5px 11px;
    border-radius: 999px;
    font-weight: 600;
}
.qw-hero-cta {
    background: #FF8533;
    color: #fff;
    font-weight: 800;
    padding: 12px 20px;
    border-radius: 10px;
    text-align: center;
    box-shadow: 0 8px 22px rgba(255,133,51,0.32);
    border: none;
    text-decoration: none;
}
.qw-hero-cta:hover { background: #F07322; color: #fff; }
.qw-hero-sec {
    flex: 1;
    background: #EAD8C4;
    color: #3B2A20;
    border: 1px solid #C49A76;
    font-weight: 700;
    text-align: center;
}
.qw-hero-sec:hover { background: #E1C9AE; color: #2C1D12; }

:root[data-theme="dark"] .qw-hero {
    background-color: #2B1E16;
    background-image:
        radial-gradient(circle at 85% 20%, rgba(255,133,51,0.22), transparent 50%),
        linear-gradient(135deg, rgba(43,30,22,0.94) 0%, rgba(61,43,32,0.90) 100%),
        url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' width='240' height='120' viewBox='0 0 240 120'%3E%3Cpath d='M0 14 Q60 9 120 15 T240 13 M0 38 Q70 44 140 36 T240 40 M0 64 Q55 59 115 66 T240 62 M0 90 Q80 96 160 88 T240 92 M0 112 Q65 107 130 113 T240 110' fill='none' stroke='%23C49A76' stroke-width='1.5' stroke-opacity='0.22'/%3E%3C/svg%3E");
    border-color: #4A3528;
    box-shadow: 0 12px 32px rgba(0,0,0,0.32);
    color: #D4C0B0;
}
:root[data-theme="dark"] .qw-hero h1 { color: #FBF3EA; }
:root[data-theme="dark"] .qw-hero-sub { color: #D4C0B0; }
:root[data-theme="dark"] .qw-hero-badge,
:root[data-theme="dark"] .qw-hero-pill {
    background: #4A3528;
    color: #FFB380;
    border-color: rgba(255,179,128,0.22);
}
:root[data-theme="dark"] .qw-hero-sec {
    background: #4A3528;
    color: #F0DFD0;
    border-color: #6B4D3B;
}
:root[data-theme="dark"] .qw-hero-sec:hover { background: #5C4333; color: #FBF3EA; }

/* Interactive AIQC 2027 & Monthly Challenger Styles */
.aiqc-interactive-card {
    cursor: pointer;
    transition: transform .18s ease, box-shadow .18s ease, border-color .18s ease;
    border: 1px solid var(--il-border, rgba(148,163,184,0.28));
}
.aiqc-interactive-card:hover {
    transform: translateY(-3px);
    box-shadow: 0 12px 26px rgba(217,119,6,0.16);
    border-color: #D97706;
}
.aiqc-tab-bar {
    display: flex;
    gap: 8px;
    flex-wrap: wrap;
    margin-bottom: 14px;
}
.aiqc-tab-btn {
    padding: 7px 14px;
    border-radius: 999px;
    font-size: 12.5px;
    font-weight: 700;
    border: 1px solid rgba(217,119,6,0.35);
    background: rgba(255,255,255,0.65);
    color: #92400E;
    cursor: pointer;
    transition: all .15s ease;
}
.aiqc-tab-btn.active, .aiqc-tab-btn:hover {
    background: #D97706;
    color: #fff;
    border-color: #D97706;
}
.aiqc-tab-panel { display: none; }
.aiqc-tab-panel.active { display: block; }
.aiqc-filter-pill {
    padding: 5px 11px;
    border-radius: 999px;
    font-size: 11.5px;
    font-weight: 700;
    border: 1px solid var(--il-border, #CBD5E1);
    background: transparent;
    color: var(--il-text, #334155);
    cursor: pointer;
    transition: all .15s ease;
}
.aiqc-filter-pill.active, .aiqc-filter-pill:hover {
    background: #D97706;
    color: #fff;
    border-color: #D97706;
}
.aiqc-bundle-callout {
    background: linear-gradient(135deg, rgba(254,243,199,0.55), rgba(255,237,213,0.55));
    border: 1px solid rgba(217,119,6,0.4);
    border-radius: 12px;
    padding: 13px 16px;
    margin-bottom: 16px;
    font-size: 13px;
    line-height: 1.55;
}
:root[data-theme="dark"] .aiqc-tab-btn {
    background: rgba(43,30,22,0.8);
    color: #FCD34D;
    border-color: rgba(251,191,36,0.3);
}
:root[data-theme="dark"] .aiqc-tab-btn.active,
:root[data-theme="dark"] .aiqc-tab-btn:hover {
    background: #D97706;
    color: #fff;
}
:root[data-theme="dark"] .aiqc-bundle-callout {
    background: rgba(120,53,15,0.28);
    border-color: rgba(251,191,36,0.35);
}
</style>
<section class="qw-hero">
    <div class="container">
        <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:24px;">
            <div style="max-width:640px;">
                <span class="qw-hero-badge">🏆 QUIZWIZ COMPETITIONS</span>
                <h1>Compete, Climb the Leaderboard &amp; Win Prizes</h1>
                <p class="qw-hero-sub">Join live timed quiz championships, pick your preferred 6 AM – 11 PM slot, and earn Top-3 podium certificates.</p>
                <div class="qw-hero-pills">
                    <span class="qw-hero-pill">🎒 Group A: Classes 1–5</span>
                    <span class="qw-hero-pill">🎓 Group B: Classes 6–12</span>
                    <span class="qw-hero-pill">👩‍🏫 Group C: 12th Pass (Civil Services, Teachers, College Students, etc.)</span>
                    <span class="qw-hero-pill">🕒 6 AM – 11 PM Batches</span>
                    <span class="qw-hero-pill">🏅 Instant Certificates</span>
                </div>
            </div>
            <div style="display:flex; flex-direction:column; gap:10px; min-width:220px;">
                <?php if (!$user): ?>
                    <a href="/register" class="btn qw-hero-cta">🚀 Register for QuizWiz</a>
                <?php endif; ?>
                <div style="display:flex; gap:10px; flex-wrap:wrap;">
                    <a href="/daily-quiz" class="btn btn-sm qw-hero-sec">⚡ Daily Quiz</a>
                    <a href="/puzzles" class="btn btn-sm qw-hero-sec">🧩 Brain Puzzles</a>
                </div>
            </div>
        </div>
    </div>
</section>

<section class="section-sm">
    <div class="container">
        <?php if (!empty($flashSuccess)): ?>
            <div class="alert alert-success" style="margin-bottom:16px;"><?= Helper::e($flashSuccess) ?></div>
        <?php endif; ?>
        <?php if (!empty($flashError)): ?>
            <div class="alert alert-error" style="margin-bottom:16px;"><?= Helper::e($flashError) ?></div>
        <?php endif; ?>

        <!-- INTEGRATED AIQC 2027 CHAMPIONSHIP SECTION -->
        <?php
            $annualOrigInr  = $aiqcPromo['annual_original_paise'] / 100;
            $annualDiscInr  = $aiqcPromo['active_annual_discount_paise'] / 100;
            $annualBaseInr  = $aiqcPromo['active_annual_base_paise'] / 100;
            $annualTaxInr   = $aiqcPromo['active_annual_tax_paise'] / 100;
            $annualFinalInr = $aiqcPromo['active_annual_final_paise'] / 100;
            $monthlyBaseInr  = $aiqcPromo['monthly_base_paise'] / 100;
            $monthlyTaxInr   = $aiqcPromo['monthly_tax_paise'] / 100;
            $monthlyFinalInr = $aiqcPromo['monthly_final_paise'] / 100;
            $parentId = (int)$aiqcParent['id'];
            $parentBannerUrl = \App\AiqcCourseManager::getCourseBannerUrl($parentId) . '&v=' . md5((string)($aiqcParent['banner_storage_path'] ?? $aiqcParent['thumbnail_url'] ?? 'def'));
            $aiqcCatalogPayload = [
                'parent' => [
                    'id' => $parentId,
                    'title' => (string)$aiqcParent['title'],
                    'tagline' => (string)($aiqcParent['tagline'] ?? ''),
                    'overview' => (string)($aiqcParent['overview'] ?? ''),
                    'active_from' => (string)$aiqcParent['active_from'],
                    'active_until' => (string)$aiqcParent['active_until'],
                    'banner' => $parentBannerUrl,
                    'price_base' => $annualBaseInr,
                    'price_tax' => $annualTaxInr,
                    'price_final' => $annualFinalInr,
                    'orig_price' => $annualOrigInr,
                    'owned' => $hasAnnual,
                    'is_logged_in' => (bool)$user,
                ],
                'children' => [],
            ];
            foreach ($aiqcChildren as $chItem) {
                $chId = (int)$chItem['id'];
                $chOwned = $hasAnnual || ($ownedMonthlyId === $chId) || in_array($chId, $enrolledIds, true);
                $chBlocked = !$hasAnnual && $ownedMonthlyId !== null && $ownedMonthlyId !== $chId;
                $aiqcCatalogPayload['children'][$chId] = [
                    'id' => $chId,
                    'month_number' => (int)$chItem['aiqc_month_number'],
                    'title' => (string)$chItem['title'],
                    'tagline' => (string)($chItem['tagline'] ?? ''),
                    'overview' => (string)($chItem['overview'] ?? ''),
                    'active_from' => (string)$chItem['active_from'],
                    'active_until' => (string)$chItem['active_until'],
                    'banner' => \App\AiqcCourseManager::getCourseBannerUrl($chId) . '&v=' . md5((string)($chItem['banner_storage_path'] ?? $chItem['thumbnail_url'] ?? 'def')),
                    'price_base' => $monthlyBaseInr,
                    'price_tax' => $monthlyTaxInr,
                    'price_final' => $monthlyFinalInr,
                    'owned' => $chOwned,
                    'included_by_annual' => $hasAnnual,
                    'blocked' => $chBlocked,
                    'is_logged_in' => (bool)$user,
                ];
            }
        ?>
        <div id="aiqc-2027" class="card" style="padding:clamp(16px,3vw,26px); margin-bottom:28px; border:1.5px solid #D97706; border-radius:18px; background:linear-gradient(180deg, rgba(254,243,199,0.28) 0%, transparent 100%);">
            <div style="display:grid; grid-template-columns:repeat(auto-fit, minmax(min(100%, 300px), 1fr)); gap:22px; align-items:center; margin-bottom:18px;">
                <div onclick="openAiqcDetailModal('parent', <?= $parentId ?>)" style="position:relative; cursor:pointer;" title="Click for full AIQC 2027 championship details">
                    <img src="<?= Helper::e($parentBannerUrl) ?>" alt="<?= Helper::e((string)$aiqcParent['title']) ?>" style="width:100%; aspect-ratio:16/9; object-fit:cover; border-radius:12px; display:block; border:1px solid rgba(217,119,6,0.35); background:#0f172a;">
                    <span style="position:absolute; right:10px; bottom:10px; background:rgba(15,23,42,0.78); color:#fff; font-size:11.5px; font-weight:700; padding:4px 10px; border-radius:999px;">ℹ️ Click for Full Details</span>
                </div>
                <div>
                    <div style="font-size:11px; font-weight:800; letter-spacing:0.08em; color:#B45309; text-transform:uppercase; margin-bottom:4px;">FutureNxt · QuizWiz Official National Championship</div>
                    <h2 onclick="openAiqcDetailModal('parent', <?= $parentId ?>)" style="margin:0 0 8px; font-size:clamp(1.35rem,2.6vw,1.85rem); font-weight:900; cursor:pointer;"><?= Helper::e((string)$aiqcParent['title']) ?></h2>
                    <p class="muted" style="margin:0 0 12px; font-size:13.5px; line-height:1.55;"><?= Helper::e((string)($aiqcParent['overview'] ?? '')) ?></p>
                    <div style="display:flex; flex-wrap:wrap; gap:8px; margin-bottom:14px; font-size:12px;">
                        <span class="badge badge-info">Eligibility: Everyone</span>
                        <span class="badge badge-info">Daily Quiz: One</span>
                        <span class="badge badge-info">Weekly Quiz: One</span>
                        <span class="badge badge-warning">Negative Marking: Yes</span>
                        <span class="badge badge-success">Tie-breaker: Accuracy</span>
                        <span class="badge badge-primary">Schedule: <?= Helper::e((string)$aiqcParent['active_from']) ?> to <?= Helper::e((string)$aiqcParent['active_until']) ?></span>
                    </div>
                    <div style="display:flex; gap:10px; flex-wrap:wrap; align-items:center;">
                        <button type="button" class="btn btn-sm btn-primary" onclick="openAiqcDetailModal('parent', <?= $parentId ?>)" style="background:#D97706; border-color:#D97706; font-weight:700;">ℹ️ Full Championship Details</button>
                        <a href="/all-india-quiz-championship-2027/verify-purchase" class="btn btn-sm btn-outline" style="white-space:normal; height:auto; line-height:1.35; text-align:center; max-width:100%;">Purchased on QUIZWIZ Application? Verify Here →</a>
                    </div>
                </div>
            </div>

            <!-- Interactive Information Tabs inside AIQC 2027 (All Info Beforehand) -->
            <div class="aiqc-tab-bar" role="tablist" aria-label="AIQC 2027 Information">
                <button type="button" class="aiqc-tab-btn active" onclick="switchAiqcTab('bundle', this)">🏆 Why Buy the Full Bundle &amp; Prizes</button>
                <button type="button" class="aiqc-tab-btn" onclick="switchAiqcTab('rules', this)">📋 Rules, Scoring &amp; Time Slots</button>
                <button type="button" class="aiqc-tab-btn" onclick="switchAiqcTab('compare', this)">⚖️ Annual Bundle vs Single Month</button>
            </div>

            <div id="aiqc-tab-bundle" class="aiqc-tab-panel active aiqc-bundle-callout">
                <div style="font-weight:800; color:#B45309; margin-bottom:4px;">🎯 Why Buy the Whole Annual AIQC 2027 Bundle?</div>
                <p style="margin:0 0 6px;">
                    <strong>Accumulate Every Point Across All 12 Months (Jan–Dec 2027) &amp; Win Exciting Prizes!</strong>
                    Your final National Championship ranking and eligibility for <strong>grand prizes</strong> depend on your <strong>cumulative points</strong> earned across all 12 Monthly Challengers, Daily Quizzes, and Weekly Quizzes throughout 2027.
                </p>
                <p style="margin:0;">
                    Buying a single Monthly Challenger only lets you earn points for that <strong>one month</strong> (and individual monthly purchases are limited to 1 month per student). Unlocking the <strong>Annual AIQC 2027 Package</strong> automatically gives you access to <strong>all 12 Monthly Challengers</strong>—so you never miss a quiz, maximize your year-long point total, and compete for top prizes!
                </p>
            </div>

            <div id="aiqc-tab-rules" class="aiqc-tab-panel aiqc-bundle-callout">
                <div style="font-weight:800; color:#B45309; margin-bottom:6px;">📋 Championship Format, Scoring &amp; Schedule</div>
                <ul style="margin:0; padding-left:18px; display:grid; gap:4px;">
                    <li><strong>12 Monthly Challengers:</strong> One dedicated challenge every month from January 2027 to December 2027, all housed inside AIQC 2027.</li>
                    <li><strong>Daily &amp; Weekly Quizzes:</strong> Attempt 1 Daily Quiz every day and 1 Weekly Quiz every week to steadily build your championship score.</li>
                    <li><strong>Scoring &amp; Tie-Breaker:</strong> Negative marking applies on wrong answers; ties on the leaderboard are resolved by highest accuracy.</li>
                    <li><strong>Eligibility:</strong> Open to everyone across Group A (Classes 1–5), Group B (Classes 6–12), and Group C (12th Pass / College / Civil Services / Teachers).</li>
                </ul>
            </div>

            <div id="aiqc-tab-compare" class="aiqc-tab-panel aiqc-bundle-callout">
                <div style="font-weight:800; color:#B45309; margin-bottom:6px;">⚖️ Annual Bundle vs Single Monthly Challenger</div>
                <ul style="margin:0; padding-left:18px; display:grid; gap:4px;">
                    <li><strong>Annual AIQC 2027 Package (₹<?= number_format($annualFinalInr, 2) ?>):</strong> Unlocks all <strong>12 Monthly Challengers (Jan–Dec)</strong>, full year-long point accumulation, and maximum chance to win exciting Grand Prizes (First 1,000 buyers pay ₹500 + 18% GST instead of ₹1,200 + GST).</li>
                    <li><strong>Single Monthly Challenger (₹<?= number_format($monthlyFinalInr, 2) ?>):</strong> Grants access to <strong>1 chosen month only</strong> (limit 1 individual monthly purchase per student). You can upgrade to the Annual Package anytime to unlock the remaining months and keep accumulating points.</li>
                </ul>
            </div>

            <!-- Annual Package Highlight Card -->
            <div class="card aiqc-interactive-card" onclick="if(!event.target.closest('button,a')) openAiqcDetailModal('parent', <?= $parentId ?>)" style="padding:18px; margin-bottom:20px; border-left:4px solid #D97706; display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:16px; min-width:0;">
                <div style="flex:1 1 260px; min-width:0; max-width:100%;">
                    <div style="display:flex; gap:8px; align-items:center; flex-wrap:wrap; margin-bottom:6px;">
                        <span style="font-size:11px; font-weight:800; color:#D97706; text-transform:uppercase;">Complete 1-Year Annual Bundle (All 12 Monthly Challengers · Jan–Dec)</span>
                        <?php if ($aiqcPromo['is_intro_active']): ?>
                            <span class="badge badge-success" style="font-size:11px; white-space:normal; height:auto; line-height:1.3;">First 1,000 Eligible Buyers · <?= number_format((int)$aiqcPromo['slots_remaining']) ?> of <?= number_format((int)$aiqcPromo['promo_limit']) ?> slots remaining</span>
                        <?php else: ?>
                            <span class="badge badge-warning" style="font-size:11px; white-space:normal; height:auto; line-height:1.3;">Standard Annual Pricing</span>
                        <?php endif; ?>
                    </div>
                    <h3 style="margin:0 0 4px; font-size:1.1rem;"><?= Helper::e((string)$aiqcParent['title']) ?></h3>
                    <div style="font-size:14px; font-weight:800;">
                        <span style="text-decoration:line-through; color:#94A3B8; font-weight:500;">₹<?= number_format($annualOrigInr, 0) ?></span>
                        ₹<?= number_format($annualBaseInr, 0) ?>
                        <span class="muted" style="font-weight:500;">(Save ₹<?= number_format($annualDiscInr, 0) ?>) + ₹<?= number_format($annualTaxInr, 2) ?> (18% GST) =</span>
                        ₹<?= number_format($annualFinalInr, 2) ?>
                    </div>
                    <div class="muted" style="font-size:12px; margin-top:4px;">Unlock all 12 months to accumulate full-year points &amp; win exciting prizes · First 1,000 buyers: ₹500 + 18% GST (₹590) · After 1,000: ₹1,200 + 18% GST (₹1,416)</div>
                </div>
                <div style="flex-shrink:0; max-width:100%; display:flex; gap:8px; flex-wrap:wrap; align-items:center;">
                    <button type="button" class="btn btn-sm btn-outline" onclick="openAiqcDetailModal('parent', <?= $parentId ?>)">ℹ️ Details</button>
                    <?php if ($hasAnnual): ?>
                        <a href="/dashboard" class="btn btn-primary" style="background:#059669; border-color:#059669; white-space:normal; height:auto; line-height:1.35;">✓ Annual Package Active · Continue →</a>
                    <?php elseif ($user): ?>
                        <button type="button" class="btn qw-hero-cta" style="white-space:normal; height:auto; line-height:1.35; max-width:100%;" onclick="buyCourse(<?= $parentId ?>, this)">
                            Buy Annual Package (₹<?= number_format($annualFinalInr, 2) ?>)
                        </button>
                    <?php else: ?>
                        <a href="/register" class="btn qw-hero-cta" style="white-space:normal; height:auto; line-height:1.35; max-width:100%;">Register &amp; Enroll (₹<?= number_format($annualFinalInr, 2) ?>)</a>
                    <?php endif; ?>
                </div>
            </div>

            <!-- 12 Monthly Challenger Courses Inside AIQC 2027 (Interactive Grid) -->
            <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:10px; margin-bottom:12px;">
                <div>
                    <h3 style="margin:0; font-size:1.05rem;">12 Monthly Challenger Courses Inside AIQC 2027 (Jan–Dec)</h3>
                    <span class="muted" style="font-size:12px;">Click any month below to preview full details, schedule, and points before enrolling · ₹<?= number_format($monthlyBaseInr, 0) ?> + 18% GST = <strong>₹<?= number_format($monthlyFinalInr, 2) ?></strong> each</span>
                </div>
                <div style="display:flex; gap:6px; flex-wrap:wrap;">
                    <button type="button" class="aiqc-filter-pill active" onclick="filterAiqcMonths('all', this)">All 12</button>
                    <button type="button" class="aiqc-filter-pill" onclick="filterAiqcMonths('q1', this)">Q1 (Jan–Mar)</button>
                    <button type="button" class="aiqc-filter-pill" onclick="filterAiqcMonths('q2', this)">Q2 (Apr–Jun)</button>
                    <button type="button" class="aiqc-filter-pill" onclick="filterAiqcMonths('q3', this)">Q3 (Jul–Sep)</button>
                    <button type="button" class="aiqc-filter-pill" onclick="filterAiqcMonths('q4', this)">Q4 (Oct–Dec)</button>
                </div>
            </div>
            <div id="aiqcMonthlyGrid" style="display:grid; grid-template-columns:repeat(auto-fill, minmax(min(100%, 260px), 1fr)); gap:16px;">
                <?php foreach ($aiqcChildren as $ch):
                    $mcid = (int)$ch['id'];
                    $mNum = (int)$ch['aiqc_month_number'];
                    $mQuarter = 'q' . (int)ceil($mNum / 3);
                    $mOwned = $hasAnnual || ($ownedMonthlyId === $mcid) || in_array($mcid, $enrolledIds, true);
                    $mBlocked = !$hasAnnual && $ownedMonthlyId !== null && $ownedMonthlyId !== $mcid;
                ?>
                    <div class="card course-card aiqc-interactive-card aiqc-month-card" data-quarter="<?= $mQuarter ?>" data-title="<?= Helper::e(strtolower((string)$ch['title'])) ?>" onclick="if(!event.target.closest('button,a')) openAiqcDetailModal('child', <?= $mcid ?>)" style="padding:14px; display:flex; flex-direction:column; justify-content:space-between; gap:10px; border-radius:14px;">
                        <div>
                            <div style="position:relative; margin-bottom:10px;">
                                <img src="<?= Helper::e(\App\AiqcCourseManager::getCourseBannerUrl($mcid)) ?>&amp;v=<?= md5((string)($ch['banner_storage_path'] ?? $ch['thumbnail_url'] ?? 'def')) ?>" alt="<?= Helper::e((string)$ch['title']) ?>" loading="lazy" style="width:100%; aspect-ratio:16/9; object-fit:cover; border-radius:8px; display:block; background:#0f172a;">
                                <span style="position:absolute; right:6px; bottom:6px; background:rgba(15,23,42,0.78); color:#fff; font-size:10.5px; font-weight:700; padding:2px 8px; border-radius:999px;">ℹ️ View Info</span>
                            </div>
                            <div style="font-size:11px; font-weight:800; color:#D97706;">MONTH <?= $mNum ?> OF 12</div>
                            <h4 style="margin:4px 0; font-size:15px;"><?= Helper::e((string)$ch['title']) ?></h4>
                            <p class="muted" style="font-size:12px; margin:0 0 6px;"><?= Helper::e((string)$ch['active_from']) ?> to <?= Helper::e((string)$ch['active_until']) ?></p>
                            <div style="font-size:13px; font-weight:800;">₹<?= number_format($monthlyBaseInr, 0) ?> + 18% GST = ₹<?= number_format($monthlyFinalInr, 2) ?></div>
                        </div>
                        <div style="display:flex; flex-direction:column; gap:6px;">
                            <button type="button" class="btn btn-xs btn-outline-secondary" style="width:100%; font-size:11.5px;" onclick="openAiqcDetailModal('child', <?= $mcid ?>)">ℹ️ View Details &amp; Rules</button>
                            <?php if ($mOwned): ?>
                                <div style="display:flex; justify-content:space-between; align-items:center; gap:8px; flex-wrap:wrap;">
                                    <span class="badge badge-success">✓ <?= $hasAnnual ? 'Included (Annual)' : 'Enrolled' ?></span>
                                    <a href="/dashboard" class="btn btn-sm btn-outline-primary">Continue →</a>
                                </div>
                            <?php elseif ($mBlocked): ?>
                                <span class="muted" style="font-size:11.5px;">Unavailable (1 monthly limit reached; upgrade to Annual above)</span>
                            <?php elseif ($user): ?>
                                <button type="button" class="btn btn-sm btn-outline" style="width:100%;" onclick="buyCourse(<?= $mcid ?>, this)">
                                    Buy Now (₹<?= number_format($monthlyFinalInr, 2) ?>)
                                </button>
                            <?php else: ?>
                                <a href="/login" class="btn btn-sm btn-outline" style="width:100%;">Log in to Buy (₹<?= number_format($monthlyFinalInr, 2) ?>)</a>
                            <?php endif; ?>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>
        </div>
        <?php if (!empty($courses)): ?>
            <div style="display:flex; gap:12px; margin-bottom:22px; flex-wrap:wrap; align-items:center; justify-content:space-between;">
                <input type="text" id="courseSearch" class="form-control" placeholder="Search other QuizWiz courses..." style="max-width:360px;" oninput="filterCourses()">
                <div class="muted" style="font-size:13.5px;">Showing <strong><?= count($courses) ?></strong> additional courses</div>
            </div>
            <div id="courseGrid" style="display:grid; grid-template-columns:repeat(auto-fill, minmax(min(100%, 300px), 1fr)); gap:22px;">
                <?php foreach ($courses as $c): ?>
                    <?php
                        $cid = (int)$c['id'];
                        $baseFee = (float)($c['fee'] ?? 0);
                        $price = Aiverse::effectiveFee($c);
                        $isEnrolled = in_array($cid, $enrolledIds, true);
                        $isDeactivated = (($c['status'] ?? '') === 'archived');
                        $thumb = $c['thumbnail_url'] ?? '';
                        $isHighlighted = ((int)($_GET['course'] ?? 0) === $cid);
                    ?>
                    <div id="course-card-<?= $cid ?>" class="card course-card" data-title="<?= Helper::e(strtolower($c['title'] ?? '')) ?>" style="display:flex; flex-direction:column; overflow:hidden; padding:0; border-radius:16px; transition:transform .18s ease, box-shadow .18s ease;<?= $isHighlighted ? ' border:2px solid #FF7A18; box-shadow:0 12px 28px rgba(255,122,24,0.22);' : ' box-shadow:0 4px 18px rgba(15,23,42,0.06);' ?>">
                        <?php if ($thumb): ?>
                            <div onclick="openPosterModal('<?= Helper::e($thumb) ?>', <?= htmlspecialchars(json_encode($c['title']), ENT_QUOTES, 'UTF-8') ?>)" title="Click to view full poster" style="position:relative; width:100%; height:200px; background:#FFF8EB; cursor:zoom-in; overflow:hidden; border-bottom:1px solid var(--il-border);">
                                <img src="<?= Helper::e($thumb) ?>" alt="<?= Helper::e($c['title']) ?>" width="400" height="240" loading="lazy" decoding="async" style="width:100%; height:100%; object-fit:contain; display:block; transition:transform .2s ease;" onmouseover="this.style.transform='scale(1.03)'" onmouseout="this.style.transform='scale(1)'">
                                <span style="position:absolute; right:8px; bottom:8px; background:rgba(15,23,42,0.72); color:#fff; font-size:11px; font-weight:700; padding:3px 8px; border-radius:999px;">🔍 View Poster</span>
                            </div>
                        <?php else: ?>
                            <div style="height:86px; background:linear-gradient(135deg,#FF7A18,#F59E0B); display:flex; align-items:center; justify-content:space-between; padding:0 18px; color:#fff;">
                                <span style="font-weight:800; font-size:13px; text-transform:uppercase; letter-spacing:0.04em;"><?= Helper::e($c['category'] ?? 'QuizWiz') ?></span>
                                <span style="font-size:26px;">🎯</span>
                            </div>
                        <?php endif; ?>
                        <div style="padding:16px; flex:1; display:flex; flex-direction:column;">
                            <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:6px; gap:6px;">
                                <span class="badge badge-primary"><?= Helper::e($c['duration'] ?? 'Test Series') ?></span>
                                <?php if ($isEnrolled): ?>
                                    <span class="badge badge-success">Enrolled ✓</span>
                                <?php elseif ($isDeactivated): ?>
                                    <span class="badge" style="background:#FEE2E2; color:#991B1B; font-weight:700;">⛔ Deactivated</span>
                                <?php elseif (!empty($c['is_starred'])): ?>
                                    <span class="badge" style="background:#FEF3C7; color:#92400E;">⭐ Featured</span>
                                <?php endif; ?>
                            </div>
                            <h3 style="margin:0 0 6px; font-size:17px;"><?= Helper::e($c['title']) ?></h3>
                            <?php if (!empty($c['prize_info'])): ?>
                                <div style="margin-bottom:6px;"><span class="badge" style="background:#ECFDF5; color:#065F46; font-weight:700;">🏆 <?= Helper::e($c['prize_info']) ?></span></div>
                            <?php endif; ?>
                            <p class="muted" style="font-size:13px; margin:0 0 12px; flex:1;"><?= Helper::e(mb_strimwidth((string)($c['tagline'] ?: $c['overview'] ?? ''), 0, 105, '...')) ?></p>
                            <?php if ($user): ?>
                                <?php
                                    $slotCounts = Aiverse::slotCountsForCourse($cid);
                                    $currentSlot = $enrolledSlotMap[$cid] ?? '';
                                    $currentSlotBase = $currentSlot !== '' ? explode(' (Batch', $currentSlot)[0] : '';
                                    $defaultSelected = false;
                                ?>
                                <?php if (!$isEnrolled): ?>
                                    <?php
                                        $fullSlots = [];
                                        foreach (Aiverse::TIME_SLOTS as $sl) {
                                            if (($slotCounts[$sl] ?? 0) >= 50) $fullSlots[] = $sl;
                                        }
                                    ?>
                                <?php elseif ($currentSlotBase === ''): ?>
                                    <form method="post" action="/aiverse/enroll" style="margin-bottom:12px;">
                                        <input type="hidden" name="csrf" value="<?= Helper::e(Session::csrfToken()) ?>">
                                        <input type="hidden" name="action" value="update_slot">
                                        <input type="hidden" name="course_id" value="<?= $cid ?>">
                                        <label class="label" style="font-size:11.5px; font-weight:700; margin-bottom:4px; display:block;">🕒 Select Your Test Time Slot</label>
                                        <div style="display:flex; gap:6px; align-items:center;">
                                            <select name="batch_slot" class="form-control" style="font-size:12px; padding:5px 8px; flex:1;">
                                                <?php foreach (Aiverse::TIME_SLOTS as $sl): ?>
                                                    <?php $isFull = (($slotCounts[$sl] ?? 0) >= 50); ?>
                                                    <option value="<?= Helper::e($sl) ?>"<?= $isFull ? ' disabled style="color:#94A3B8; background:#F1F5F9;"' : '' ?>><?= Helper::e($sl) ?><?= $isFull ? ' (Full)' : '' ?></option>
                                                <?php endforeach; ?>
                                            </select>
                                            <button type="submit" class="btn btn-xs btn-primary">Save</button>
                                        </div>
                                    </form>
                                <?php else: ?>
                                    <div style="margin-bottom:12px; display:flex; align-items:center; justify-content:space-between; flex-wrap:wrap; gap:6px; background:#EEF2FF; padding:8px 10px; border-radius:8px;">
                                        <span style="font-size:12px; font-weight:700; color:#3730A3;">🕒 Slot: <?= Helper::e($currentSlotBase) ?></span>
                                        <a href="/dashboard" style="font-size:11.5px; font-weight:700; color:#FF7A18; text-decoration:underline;">Request Change →</a>
                                    </div>
                                <?php endif; ?>
                            <?php endif; ?>
                            <div style="display:flex; align-items:center; justify-content:space-between; flex-wrap:wrap; gap:10px; border-top:1px solid var(--il-border); padding-top:12px;">
                                <div style="flex-shrink:0;">
                                    <?php if ($price > 0): ?>
                                        <span style="font-size:19px; font-weight:800; color:var(--il-text);">₹<?= number_format($price, 2) ?></span>
                                        <?php if (!empty($c['apply_gst'])): ?>
                                            <div class="muted" style="font-size:10.5px;">₹<?= number_format($baseFee, 0) ?> + 18% GST</div>
                                        <?php endif; ?>
                                    <?php else: ?>
                                        <span style="font-size:17px; font-weight:800; color:#16A34A;">FREE</span>
                                    <?php endif; ?>
                                </div>
                                <div style="display:flex; align-items:center; gap:8px; flex-wrap:wrap; justify-content:flex-end; max-width:100%;">
                                    <button type="button" class="btn btn-sm btn-outline-secondary" onclick="openShareModal(<?= $cid ?>, <?= htmlspecialchars(json_encode($c['title']), ENT_QUOTES, 'UTF-8') ?>, <?= htmlspecialchars(json_encode($c['prize_info'] ?? ''), ENT_QUOTES, 'UTF-8') ?>)" title="Share course">📤 Share</button>
                                    <?php if ($isEnrolled): ?>
                                        <a href="/dashboard" class="btn btn-sm btn-outline-primary" style="white-space:nowrap;">Open Tests →</a>
                                    <?php elseif ($isDeactivated): ?>
                                        <button type="button" class="btn btn-sm btn-outline-secondary" disabled style="white-space:nowrap; opacity:0.65; cursor:not-allowed;">🚫 Registrations Closed</button>
                                    <?php elseif (!$user): ?>
                                        <a href="/register" class="btn btn-sm btn-primary" style="white-space:nowrap;">Register &amp; Compete →</a>
                                    <?php elseif ($price <= 0): ?>
                                        <form id="freeEnrollForm_<?= $cid ?>" method="post" action="/aiverse/enroll" style="margin:0;">
                                            <input type="hidden" name="csrf" value="<?= Helper::e(Session::csrfToken()) ?>">
                                            <input type="hidden" name="course_id" value="<?= $cid ?>">
                                            <input type="hidden" name="batch_slot" value="">
                                            <button type="button" class="btn btn-sm btn-success" style="white-space:nowrap;"
                                                onclick="openSlotPickerModal(<?= $cid ?>, <?= htmlspecialchars(json_encode($c['title']), ENT_QUOTES, 'UTF-8') ?>, 'FREE', true, this, <?= htmlspecialchars(json_encode($fullSlots ?? []), ENT_QUOTES, 'UTF-8') ?>)">Enroll Free</button>
                                        </form>
                                    <?php else: ?>
                                        <button type="button" class="btn btn-sm btn-primary" style="white-space:nowrap;"
                                            onclick="openSlotPickerModal(<?= $cid ?>, <?= htmlspecialchars(json_encode($c['title']), ENT_QUOTES, 'UTF-8') ?>, <?= htmlspecialchars(json_encode('₹' . number_format($price, 2)), ENT_QUOTES, 'UTF-8') ?>, false, this, <?= htmlspecialchars(json_encode($fullSlots ?? []), ENT_QUOTES, 'UTF-8') ?>)">Buy Now</button>
                                    <?php endif; ?>
                                </div>
                            </div>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </div>
</section>

<?php require \App\Helper::view('quizwiz/_share_modal.php'); ?>

<div id="qwSlotModal" onclick="if(event.target===this)this.style.display='none'" style="display:none; position:fixed; inset:0; background:rgba(15,23,42,0.82); z-index:99999; align-items:center; justify-content:center; padding:18px;">
    <div style="background:#fff; color:#0F172A; border-radius:16px; max-width:460px; width:100%; padding:22px; box-shadow:0 24px 60px rgba(0,0,0,0.4); z-index:100000;">
        <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:10px;">
            <h3 style="margin:0; font-size:17px;">🕒 Select Your Competition Time Slot</h3>
            <button type="button" class="btn btn-xs btn-outline-secondary" onclick="document.getElementById('qwSlotModal').style.display='none'">✕</button>
        </div>
        <div id="qwSlotCourseInfo" style="font-size:13.5px; font-weight:700; color:#FF7A18; margin-bottom:10px;"></div>
        <div style="background:#FFF7ED; border:1px solid #FED7AA; color:#9A3412; border-radius:10px; padding:10px 12px; font-size:12.5px; line-height:1.45; margin-bottom:14px;">
            ⚠️ You can <strong>only play during your selected 1-hour slot</strong>. Changing slots after purchase requires Admin approval.
        </div>
        <label class="label" style="font-size:12.5px; font-weight:700; display:block; margin-bottom:6px;">Choose Time Slot (6:00 AM – 11:00 PM) *</label>
        <select id="qwModalSlotSelect" class="form-control" style="width:100%; padding:10px; font-size:13.5px; margin-bottom:14px;">
            <option value="">— Select your preferred time slot —</option>
            <?php foreach (Aiverse::TIME_SLOTS as $sl): ?>
                <option value="<?= Helper::e($sl) ?>"><?= Helper::e($sl) ?></option>
            <?php endforeach; ?>
        </select>
        <div id="qwSlotError" style="display:none; color:#DC2626; font-size:12.5px; font-weight:600; margin-bottom:10px;"></div>
        <div style="display:flex; gap:10px; justify-content:flex-end;">
            <button type="button" class="btn btn-sm btn-outline-secondary" onclick="document.getElementById('qwSlotModal').style.display='none'">Cancel</button>
            <button type="button" id="qwSlotConfirmBtn" class="btn btn-sm btn-primary" onclick="confirmSlotAndProceed()">Confirm Slot &amp; Proceed →</button>
        </div>
    </div>
</div>

<div id="qwAiqcDetailModal" onclick="if(event.target===this)this.style.display='none'" style="display:none; position:fixed; inset:0; background:rgba(15,23,42,0.84); z-index:99999; align-items:center; justify-content:center; padding:18px;">
    <div style="background:#fff; color:#0F172A; border-radius:16px; max-width:640px; width:100%; max-height:90vh; overflow-y:auto; box-shadow:0 24px 60px rgba(0,0,0,0.45); z-index:100000;">
        <div style="display:flex; justify-content:space-between; align-items:center; padding:14px 18px; border-bottom:1px solid #E2E8F0; position:sticky; top:0; background:#fff; z-index:2;">
            <div>
                <div id="qwAiqcModalKicker" style="font-size:11px; font-weight:800; color:#D97706; text-transform:uppercase; letter-spacing:0.06em;"></div>
                <h3 id="qwAiqcModalTitle" style="margin:2px 0 0; font-size:17px; font-weight:800;"></h3>
            </div>
            <button type="button" class="btn btn-xs btn-outline-secondary" onclick="document.getElementById('qwAiqcDetailModal').style.display='none'">✕ Close</button>
        </div>
        <div style="padding:18px;">
            <img id="qwAiqcModalBanner" src="" alt="" style="width:100%; aspect-ratio:16/9; object-fit:cover; border-radius:10px; margin-bottom:14px; display:block; background:#0f172a;">
            <div id="qwAiqcModalBadges" style="display:flex; flex-wrap:wrap; gap:6px; margin-bottom:12px;"></div>
            <p id="qwAiqcModalOverview" style="font-size:13.5px; line-height:1.55; color:#334155; margin:0 0 14px;"></p>
            <div style="background:#FFFBEB; border:1px solid #FDE68A; border-radius:10px; padding:12px 14px; margin-bottom:14px; font-size:12.5px; line-height:1.55; color:#78350F;">
                <div style="font-weight:800; margin-bottom:4px;">🏆 Points &amp; Bundle Advantage</div>
                <div id="qwAiqcModalBundleNote"></div>
            </div>
            <div style="background:#F8FAFC; border:1px solid #E2E8F0; border-radius:10px; padding:12px 14px; margin-bottom:16px; font-size:12.5px; color:#334155;">
                <div style="font-weight:800; margin-bottom:6px; color:#0F172A;">📋 Included Format &amp; Rules</div>
                <ul style="margin:0; padding-left:18px; display:grid; gap:3px;">
                    <li><strong>Daily Quiz:</strong> 1 per day · <strong>Weekly Quiz:</strong> 1 per week</li>
                    <li><strong>Negative Marking:</strong> Yes · <strong>Tie-Breaker:</strong> Accuracy</li>
                    <li><strong>Eligibility:</strong> Everyone (Groups A, B &amp; C)</li>
                </ul>
            </div>
            <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:12px; border-top:1px solid #E2E8F0; padding-top:14px;">
                <div>
                    <div id="qwAiqcModalPrice" style="font-size:18px; font-weight:800; color:#0F172A;"></div>
                    <div id="qwAiqcModalPriceSub" style="font-size:11.5px; color:#64748B;"></div>
                </div>
                <div id="qwAiqcModalActions" style="display:flex; gap:8px; flex-wrap:wrap;"></div>
            </div>
        </div>
    </div>
</div>

<div id="qwPosterModal" onclick="if(event.target===this)this.style.display='none'" style="display:none; position:fixed; inset:0; background:rgba(15,23,42,0.88); z-index:99999; align-items:center; justify-content:center; padding:20px;">
    <div style="position:relative; max-width:760px; width:100%; background:#fff; border-radius:14px; overflow:hidden; box-shadow:0 24px 60px rgba(0,0,0,0.45); z-index:100000;">
        <div style="display:flex; justify-content:space-between; align-items:center; padding:12px 16px; border-bottom:1px solid #E2E8F0; background:#fff;">
            <strong id="qwPosterTitle" style="font-size:15px; color:#0F172A;">Course Poster</strong>
            <button type="button" class="btn btn-xs btn-outline-secondary" onclick="document.getElementById('qwPosterModal').style.display='none'">✕ Close</button>
        </div>
        <div style="background:#0F172A; display:flex; align-items:center; justify-content:center; max-height:80vh; overflow:auto; padding:12px;">
            <img id="qwPosterImg" src="" alt="Poster" style="max-width:100%; max-height:76vh; object-fit:contain; display:block; border-radius:6px;">
        </div>
    </div>
</div>

<script src="https://checkout.razorpay.com/v1/checkout.js"></script>
<script>
const QW_CSRF = <?= json_encode(Session::csrfToken()) ?>;
const QW_AIQC_CATALOG = <?= json_encode($aiqcCatalogPayload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?>;

function switchAiqcTab(tabKey, btn) {
    document.querySelectorAll('#aiqc-2027 .aiqc-tab-btn').forEach(b => b.classList.remove('active'));
    document.querySelectorAll('#aiqc-2027 .aiqc-tab-panel').forEach(p => p.classList.remove('active'));
    if (btn) btn.classList.add('active');
    const panel = document.getElementById('aiqc-tab-' + tabKey);
    if (panel) panel.classList.add('active');
}

function filterAiqcMonths(quarter, btn) {
    document.querySelectorAll('#aiqc-2027 .aiqc-filter-pill').forEach(b => b.classList.remove('active'));
    if (btn) btn.classList.add('active');
    document.querySelectorAll('#aiqcMonthlyGrid .aiqc-month-card').forEach(card => {
        card.style.display = (quarter === 'all' || card.dataset.quarter === quarter) ? 'flex' : 'none';
    });
}

function openAiqcDetailModal(kind, id) {
    const item = kind === 'parent' ? QW_AIQC_CATALOG.parent : (QW_AIQC_CATALOG.children || {})[id];
    if (!item) return;
    const modal = document.getElementById('qwAiqcDetailModal');
    if (modal.parentElement !== document.body) document.body.appendChild(modal);

    document.getElementById('qwAiqcModalKicker').textContent = kind === 'parent'
        ? 'Complete 1-Year Annual Package (Jan–Dec 2027)'
        : 'AIQC 2027 · Month ' + item.month_number + ' of 12';
    document.getElementById('qwAiqcModalTitle').textContent = item.title;
    document.getElementById('qwAiqcModalBanner').src = item.banner;
    document.getElementById('qwAiqcModalOverview').textContent = item.overview || item.tagline || '';

    const badgesEl = document.getElementById('qwAiqcModalBadges');
    badgesEl.innerHTML = '';
    const badges = [
        { text: '📅 ' + item.active_from + ' to ' + item.active_until, cls: 'badge-primary' },
        { text: kind === 'parent' ? '12 Months Included' : '1 Month Access', cls: 'badge-info' },
        { text: 'Negative Marking: Yes', cls: 'badge-warning' },
        { text: 'Tie-breaker: Accuracy', cls: 'badge-success' }
    ];
    badges.forEach(b => {
        const span = document.createElement('span');
        span.className = 'badge ' + b.cls;
        span.textContent = b.text;
        badgesEl.appendChild(span);
    });

    const bundleNoteEl = document.getElementById('qwAiqcModalBundleNote');
    if (kind === 'parent') {
        bundleNoteEl.textContent = 'Includes all 12 Monthly Challengers (January–December 2027). Play every month to accumulate maximum points across the entire year, climb the National Leaderboard, and win exciting Grand Prizes!';
    } else {
        bundleNoteEl.textContent = 'Points earned in ' + item.title + ' count toward the AIQC 2027 leaderboard. Note: Individual monthly purchases are limited to 1 month. To accumulate points across all 12 months (Jan–Dec) and compete for exciting Grand Prizes, choose the Annual AIQC 2027 Bundle!';
    }

    document.getElementById('qwAiqcModalPrice').textContent = '₹' + Number(item.price_final).toFixed(2);
    document.getElementById('qwAiqcModalPriceSub').textContent = '₹' + Number(item.price_base).toFixed(0) + ' + ₹' + Number(item.price_tax).toFixed(2) + ' (18% GST)';

    const actionsEl = document.getElementById('qwAiqcModalActions');
    actionsEl.innerHTML = '';
    if (item.owned) {
        const a = document.createElement('a');
        a.href = '/dashboard';
        a.className = 'btn btn-sm btn-primary';
        a.style.background = '#059669';
        a.style.borderColor = '#059669';
        a.textContent = item.included_by_annual ? '✓ Included in Annual · Continue →' : '✓ Enrolled · Continue →';
        actionsEl.appendChild(a);
    } else if (kind === 'child' && item.blocked) {
        const upgradeBtn = document.createElement('button');
        upgradeBtn.type = 'button';
        upgradeBtn.className = 'btn btn-sm qw-hero-cta';
        upgradeBtn.textContent = 'Upgrade to Annual Bundle (₹' + Number(QW_AIQC_CATALOG.parent.price_final).toFixed(2) + ')';
        upgradeBtn.onclick = function () {
            modal.style.display = 'none';
            buyCourse(QW_AIQC_CATALOG.parent.id, upgradeBtn);
        };
        actionsEl.appendChild(upgradeBtn);
    } else if (item.is_logged_in) {
        const buyBtn = document.createElement('button');
        buyBtn.type = 'button';
        buyBtn.className = 'btn btn-sm qw-hero-cta';
        buyBtn.textContent = kind === 'parent'
            ? 'Buy Annual Package (₹' + Number(item.price_final).toFixed(2) + ')'
            : 'Buy This Month (₹' + Number(item.price_final).toFixed(2) + ')';
        buyBtn.onclick = function () {
            buyCourse(item.id, buyBtn);
        };
        actionsEl.appendChild(buyBtn);
    } else {
        const loginA = document.createElement('a');
        loginA.href = kind === 'parent' ? '/register' : '/login';
        loginA.className = 'btn btn-sm qw-hero-cta';
        loginA.textContent = kind === 'parent'
            ? 'Register & Enroll (₹' + Number(item.price_final).toFixed(2) + ')'
            : 'Log in to Buy (₹' + Number(item.price_final).toFixed(2) + ')';
        actionsEl.appendChild(loginA);
    }

    modal.style.display = 'flex';
}

function openPosterModal(src, title) {
    const modal = document.getElementById('qwPosterModal');
    if (modal.parentElement !== document.body) document.body.appendChild(modal);
    document.getElementById('qwPosterImg').src = src;
    document.getElementById('qwPosterTitle').textContent = title || 'Course Poster';
    modal.style.display = 'flex';
}
<?php if (!empty($_GET['course'])): ?>
document.addEventListener('DOMContentLoaded', () => {
    const el = document.getElementById('course-card-<?= (int)$_GET['course'] ?>');
    if (el) el.scrollIntoView({ behavior: 'smooth', block: 'center' });
});
<?php endif; ?>
function filterCourses() {
    const q = (document.getElementById('courseSearch').value || '').toLowerCase().trim();
    document.querySelectorAll('.course-card').forEach(card => {
        card.style.display = card.dataset.title.includes(q) ? 'flex' : 'none';
    });
}
let qwPendingPurchase = null;
function openSlotPickerModal(courseId, title, priceLabel, isFree, triggerBtn, fullSlots) {
    const modal = document.getElementById('qwSlotModal');
    if (modal.parentElement !== document.body) document.body.appendChild(modal);
    qwPendingPurchase = { courseId, isFree, triggerBtn };
    document.getElementById('qwSlotCourseInfo').textContent = title + ' · ' + priceLabel;
    const errEl = document.getElementById('qwSlotError');
    errEl.style.display = 'none';
    const sel = document.getElementById('qwModalSlotSelect');
    sel.value = '';
    const fullSet = new Set(Array.isArray(fullSlots) ? fullSlots : []);
    Array.from(sel.options).forEach(opt => {
        if (!opt.value) return;
        const isFull = fullSet.has(opt.value);
        opt.disabled = isFull;
        opt.textContent = opt.value + (isFull ? ' (Full)' : '');
        opt.style.color = isFull ? '#94A3B8' : '';
        opt.style.backgroundColor = isFull ? '#F1F5F9' : '';
    });
    modal.style.display = 'flex';
}
function confirmSlotAndProceed() {
    if (!qwPendingPurchase) return;
    const sel = document.getElementById('qwModalSlotSelect');
    const errEl = document.getElementById('qwSlotError');
    const chosenSlot = sel.value;
    if (!chosenSlot) {
        errEl.textContent = 'Please select a time slot before proceeding.';
        errEl.style.display = 'block';
        return;
    }
    const { courseId, isFree, triggerBtn } = qwPendingPurchase;
    document.getElementById('qwSlotModal').style.display = 'none';
    if (isFree) {
        const form = document.getElementById('freeEnrollForm_' + courseId);
        if (form) {
            form.querySelector('[name=batch_slot]').value = chosenSlot;
            form.submit();
        }
    } else {
        buyCourse(courseId, triggerBtn, chosenSlot);
    }
}
async function buyCourse(courseId, btn, preselectedSlot) {
    const chosenSlot = preselectedSlot || '';
    const orig = btn.innerText;
    btn.disabled = true;
    btn.innerText = 'Starting...';
    try {
        const res = await fetch('/payment/create-order', {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                'X-CSRF-TOKEN': QW_CSRF
            },
            body: JSON.stringify({ course_id: courseId, batch_slot: chosenSlot, csrf: QW_CSRF })
        });
        const order = await res.json();
        if (!order.success) {
            alert(order.error || 'Could not start payment.');
            btn.disabled = false;
            btn.innerText = orig;
            return;
        }
        const rzp = new Razorpay({
            key: order.key_id,
            amount: order.amount,
            currency: order.currency,
            name: order.company_name,
            description: order.description,
            order_id: order.order_id,
            prefill: order.prefill,
            theme: { color: order.theme_color || '#FF7A18' },
            handler: async function (response) {
                const vRes = await fetch('/payment/verify', {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/json',
                        'X-CSRF-TOKEN': QW_CSRF
                    },
                    body: JSON.stringify({
                        razorpay_order_id: response.razorpay_order_id,
                        razorpay_payment_id: response.razorpay_payment_id,
                        razorpay_signature: response.razorpay_signature,
                        course_id: courseId,
                        batch_slot: chosenSlot,
                        amount: order.amount_inr,
                        csrf: QW_CSRF
                    })
                });
                const vData = await vRes.json();
                if (vData.success) {
                    window.location.href = '/dashboard';
                } else {
                    alert(vData.error || 'Verification failed');
                }
            },
            modal: {
                ondismiss: function () { btn.disabled = false; btn.innerText = orig; }
            }
        });
        rzp.open();
    } catch (e) {
        alert('Network error starting checkout.');
        btn.disabled = false;
        btn.innerText = orig;
    }
}
</script>
<?php require \App\Helper::view('layouts/footer.php'); ?>
