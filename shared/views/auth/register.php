<?php
use App\Helper;
use App\Session;
use App\School;

$host = strtolower(explode(':', $_SERVER['HTTP_HOST'] ?? '')[0]);
$isQuizWizPortal = ($host === 'quizwiz.infintylearning.net');

$type = $isQuizWizPortal ? 'student' : ($_GET['type'] ?? 'student');
$type = in_array($type, ['student','teacher'], true) ? $type : 'student';
$pageTitle = $isQuizWizPortal ? 'QuizWiz Registration' : (ucfirst($type) . ' Registration — Infinity Learning');
$error = Session::flash('error');

$schools = School::activeForDropdown();
$quizWizSchoolId = 0;
foreach ($schools as $s) {
    if (School::isQuizWiz((int)$s['id'])) {
        $quizWizSchoolId = (int)$s['id'];
        break;
    }
}

require \App\Helper::view('layouts/header.php');
?>
<?php if ($isQuizWizPortal): ?>
<section class="auth-split">
    <div class="auth-split-side">
        <div class="auth-split-side-inner">
            <a href="/" class="auth-split-brand">
                <span class="brand-infinity">Quiz<span style="color:#FF7A18;">Wiz</span></span>
                <span class="brand-learning">BY INFINITY LEARNING</span>
            </a>
            <h2>Register for QuizWiz</h2>
            <p class="auth-split-sub">
                Quick 30-second signup for QuizWiz competitions, daily quizzes, and leaderboard prizes.
            </p>
            <ul class="auth-split-list">
                <li><span class="feature-check">✓</span> Compete in timed live quiz championships</li>
                <li><span class="feature-check">✓</span> Choose your preferred 6 AM – 11 PM slot</li>
                <li><span class="feature-check">✓</span> Win prizes &amp; Top-3 podium certificates</li>
            </ul>
        </div>
    </div>

    <div class="auth-split-main">
        <div class="auth-card" style="max-width:560px">
            <h2>QuizWiz Registration</h2>
            <p class="muted" style="margin-bottom:1rem">
                Enter your details below. We'll verify your phone with a quick OTP.
            </p>

            <?php if ($error): ?>
                <div class="alert alert-error"><?= Helper::e($error) ?></div>
            <?php endif; ?>

            <?php if ($quizWizSchoolId <= 0): ?>
                <div class="alert alert-warning">
                    QuizWiz portal is not active yet. Please contact support.
                </div>
            <?php endif; ?>

            <form method="post" action="/register-handler.php">
                <input type="hidden" name="csrf" value="<?= Helper::e(Session::csrfToken()) ?>">
                <input type="hidden" name="role" value="student">
                <input type="hidden" name="quizwiz_only" value="1">
                <input type="hidden" name="school_id" value="<?= $quizWizSchoolId ?>">

                <div class="form-group">
                    <label>Name *</label>
                    <input type="text" name="full_name" required value="<?= Helper::old('full_name') ?>" placeholder="Your full name">
                </div>

                <div class="form-row">
                    <div class="form-group">
                        <label>Email *</label>
                        <input type="email" name="email" required value="<?= Helper::old('email') ?>" placeholder="you@example.com">
                    </div>
                    <div class="form-group">
                        <label>Phone *</label>
                        <input type="tel" name="phone" required placeholder="+91XXXXXXXXXX" value="<?= Helper::old('phone') ?>">
                    </div>
                </div>

                <div class="form-row">
                    <div class="form-group">
                        <label>Password *</label>
                        <input type="password" name="password" required minlength="8" placeholder="At least 8 chars (letters + numbers)">
                    </div>
                    <div class="form-group">
                        <label>Confirm Password *</label>
                        <input type="password" name="password_confirm" required placeholder="Re-enter password">
                    </div>
                </div>

                <div class="form-row">
                    <div class="form-group">
                        <label>Class / Group *</label>
                        <select name="current_class" required>
                            <option value="">— select class or group —</option>
                            <optgroup label="Group A – Classes 1 to 5">
                                <?php for ($g = 1; $g <= 5; $g++): ?>
                                    <?php $gVal = "Grade {$g}"; ?>
                                    <option value="<?= $gVal ?>" <?= Helper::old('current_class') === $gVal ? 'selected' : '' ?>>Class <?= $g ?> (Group A)</option>
                                <?php endfor; ?>
                            </optgroup>
                            <optgroup label="Group B – Classes 6 to 12">
                                <?php for ($g = 6; $g <= 12; $g++): ?>
                                    <?php $gVal = "Grade {$g}"; ?>
                                    <option value="<?= $gVal ?>" <?= Helper::old('current_class') === $gVal ? 'selected' : '' ?>>Class <?= $g ?> (Group B)</option>
                                <?php endfor; ?>
                            </optgroup>
                            <optgroup label="Group C – 12th Pass (Civil Services, Teachers, College Students, etc.)">
                                <option value="Group C - Civil Services" <?= Helper::old('current_class') === 'Group C - Civil Services' ? 'selected' : '' ?>>Civil Services Aspirant (Group C)</option>
                                <option value="Group C - Teacher" <?= Helper::old('current_class') === 'Group C - Teacher' ? 'selected' : '' ?>>Teacher (Group C)</option>
                                <option value="Group C - College Student" <?= Helper::old('current_class') === 'Group C - College Student' ? 'selected' : '' ?>>College Student (Group C)</option>
                                <option value="Group C - 12th Pass / Other" <?= Helper::old('current_class') === 'Group C - 12th Pass / Other' ? 'selected' : '' ?>>12th Pass / Other (Group C)</option>
                            </optgroup>
                            <optgroup label="Other">
                                <option value="Kindergarten" <?= Helper::old('current_class') === 'Kindergarten' ? 'selected' : '' ?>>Kindergarten / Pre-K</option>
                                <option value="College / Other" <?= Helper::old('current_class') === 'College / Other' ? 'selected' : '' ?>>College / Other</option>
                            </optgroup>
                        </select>
                    </div>
                    <div class="form-group">
                        <label>School / Institution *</label>
                        <input type="text" name="school_name" required value="<?= Helper::old('school_name') ?>" placeholder="Your school or institution">
                    </div>
                </div>

                <div class="form-row">
                    <div class="form-group">
                        <label>City *</label>
                        <input type="text" name="city" required value="<?= Helper::old('city') ?>" placeholder="e.g. Mumbai, Patna">
                    </div>
                    <div class="form-group">
                        <label>State *</label>
                        <input type="text" name="state" required value="<?= Helper::old('state') ?>" placeholder="e.g. Maharashtra, Bihar">
                    </div>
                </div>

                <div style="background:var(--surface-2, #F8FAFC); border:1px solid var(--border, #E2E8F0); border-radius:10px; padding:14px 16px; margin:16px 0;">
                    <div style="display:flex; align-items:flex-start; gap:10px; margin-bottom:10px;">
                        <input type="checkbox" name="accept_terms" id="qwAcceptTerms" value="1" required style="width:18px; height:18px; margin-top:2px; accent-color:#FF7A18; cursor:pointer;">
                        <label for="qwAcceptTerms" style="font-size:12.5px; line-height:1.45; cursor:pointer; margin:0;">
                            I agree to the <a href="/terms" target="_blank" style="font-weight:700; text-decoration:underline;">Terms</a>, <a href="/privacy" target="_blank" style="font-weight:700; text-decoration:underline;">Privacy Policy</a>, and <a href="/refund-policy" target="_blank" style="font-weight:700; text-decoration:underline;">Refund Policy</a>. <span style="color:#DC2626;">*</span>
                        </label>
                    </div>
                    <div style="display:flex; align-items:flex-start; gap:10px;">
                        <input type="checkbox" name="parent_consent" id="qwParentConsent" value="1" required style="width:18px; height:18px; margin-top:2px; accent-color:#FF7A18; cursor:pointer;">
                        <label for="qwParentConsent" style="font-size:12.5px; line-height:1.45; cursor:pointer; margin:0;">
                            <strong>Parent / Guardian Consent (DPDP 2023):</strong> Parent or legal guardian consents to student participation in QuizWiz. <span style="color:#DC2626;">*</span>
                        </label>
                    </div>
                </div>

                <button type="submit" class="btn btn-primary btn-block btn-lg"<?= $quizWizSchoolId <= 0 ? ' disabled' : '' ?>>
                    Verify OTP &amp; Register →
                </button>
            </form>

            <p class="auth-switch">
                Already registered? <a href="/login">Login here</a>
            </p>
        </div>
    </div>
</section>
<?php require \App\Helper::view('layouts/footer.php'); return; endif; ?>
<section class="auth-split">
    <div class="auth-split-side">
        <div class="auth-split-side-inner">
            <a href="/" class="auth-split-brand">
                <span class="brand-infinity">Infinity</span>
                <span class="brand-learning">L E A R N I N G</span>
            </a>
            <h2><?= $type === 'student' ? 'Start your learning journey' : 'Teach with Infinity' ?></h2>
            <p class="auth-split-sub">
                <?= $type === 'student'
                    ? 'Lessons, activities, certificates and competitions — all in one place.'
                    : 'Manage batches, upload lessons, track attendance and reward achievements.' ?>
            </p>

            <ul class="auth-split-list">
                <?php if ($type === 'student'): ?>
                    <li><span class="feature-check">✓</span> Structured lessons across all subjects</li>
                    <li><span class="feature-check">✓</span> Join school &amp; global competitions</li>
                    <li><span class="feature-check">✓</span> Earn PDF certificates instantly</li>
                    <li><span class="feature-check">✓</span> Parents can follow your progress</li>
                <?php else: ?>
                    <li><span class="feature-check">✓</span> Create batches in seconds</li>
                    <li><span class="feature-check">✓</span> Upload PDFs, videos &amp; Word docs</li>
                    <li><span class="feature-check">✓</span> Mark attendance with one click</li>
                    <li><span class="feature-check">✓</span> Generate certificates automatically</li>
                <?php endif; ?>
            </ul>
        </div>
    </div>

    <div class="auth-split-main">
        <div class="auth-card" style="max-width:640px">
            <h2><?= ucfirst($type) ?> Registration</h2>
            <p class="muted" style="margin-bottom:1rem">
                Fill in your details. We'll verify your phone with an OTP next.
            </p>

            <?php if ($error): ?>
                <div class="alert alert-error"><?= Helper::e($error) ?></div>
            <?php endif; ?>

            <?php if (!$schools): ?>
                <div class="alert alert-warning">
                    No schools are registered yet. Ask your school to contact Infinity Learning to onboard first.
                </div>
            <?php else: ?>
                <div id="standardNotice" class="alert alert-info" style="font-size:.88rem">
                    Choose your school below. Your <strong>school admin</strong> will approve your account before you can access the dashboard.
                </div>
                <div id="aiverseNotice" class="alert alert-info" style="display:none; font-size:.9rem; background:linear-gradient(135deg, rgba(99,102,241,0.12), rgba(168,85,247,0.15)); border:1.5px solid rgba(139,92,246,0.4); color:var(--il-text); margin-bottom:1rem;">
                    <div style="display:flex; align-items:center; gap:10px;">
                        <span style="font-size:24px;">🚀</span>
                        <div>
                            <strong style="color:var(--il-primary);">AIVERSE Direct Registration</strong>
                            <div style="font-size:12.5px; opacity:0.9; margin-top:2px;">
                                Enrolling in AIVERSE Artificial Intelligence &amp; Data Science programs. Simplified fast-track enrollment — only your name, contact, and address required.
                            </div>
                        </div>
                    </div>
                </div>
            <?php endif; ?>

            <form method="post" action="/register-handler.php" id="registerForm">
                <input type="hidden" name="csrf" value="<?= Helper::e(Session::csrfToken()) ?>">
                <input type="hidden" name="role" value="<?= Helper::e($type) ?>">

                <div class="form-group">
                    <label>School / Program *</label>
                    <select name="school_id" id="schoolSelect" required <?= !$schools ? 'disabled' : '' ?>>
                        <option value="">— select your school or program —</option>
                        <?php foreach ($schools as $s): ?>
                            <?php $isAiv = (strtoupper($s['name']) === 'AIVERSE' || str_contains(strtoupper($s['name']), 'AIVERSE')); ?>
                            <option value="<?= (int)$s['id'] ?>"
                                data-is-aiverse="<?= $isAiv ? '1' : '0' ?>"
                                <?= (string)Helper::old('school_id') === (string)$s['id'] ? 'selected' : '' ?>>
                                <?= $isAiv ? '🚀 ' : '' ?><?= Helper::e($s['name']) ?>
                                <?php if ($s['city']): ?> · <?= Helper::e($s['city']) ?><?php endif; ?>
                                <?php if ($s['board']): ?> (<?= Helper::e($s['board']) ?>)<?php endif; ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="form-group">
                    <label>Full Name *</label>
                    <input type="text" name="full_name" required value="<?= Helper::old('full_name') ?>">
                </div>

                <div class="form-row">
                    <div class="form-group">
                        <label>Email *</label>
                        <input type="email" name="email" required value="<?= Helper::old('email') ?>">
                    </div>
                    <div class="form-group">
                        <label>Phone *</label>
                        <input type="tel" name="phone" required placeholder="+91XXXXXXXXXX" value="<?= Helper::old('phone') ?>">
                    </div>
                </div>

                <small class="muted" style="display:block;margin-top:-.5rem;margin-bottom:.85rem">
                    We'll send a 6-digit OTP to this number to verify it.
                </small>

                <div class="form-row">
                    <div class="form-group">
                        <label>Password *</label>
                        <input type="password" name="password" required minlength="8">
                        <small>At least 8 characters with letters and numbers.</small>
                    </div>
                    <div class="form-group">
                        <label>Confirm Password *</label>
                        <input type="password" name="password_confirm" required>
                    </div>
                </div>

                <!-- ADDRESS FIELDS -->
                <div class="form-row">
                    <div class="form-group">
                        <label>State *</label>
                        <input type="text" name="state" id="stateInput" required value="<?= Helper::old('state') ?>" placeholder="e.g. Maharashtra, Bihar">
                    </div>
                    <div class="form-group" id="districtGroup">
                        <label>District <span id="districtStar">*</span></label>
                        <input type="text" name="district" id="districtInput" value="<?= Helper::old('district') ?>" placeholder="e.g. Pune, Patna">
                    </div>
                </div>

                <div class="form-row">
                    <div class="form-group">
                        <label>City *</label>
                        <input type="text" name="city" id="cityInput" required value="<?= Helper::old('city') ?>" placeholder="e.g. Mumbai, Patna">
                    </div>
                    <div class="form-group" id="pincodeGroup">
                        <label>Pin Code <span id="pincodeStar">*</span></label>
                        <input type="text" name="pincode" id="pincodeInput" maxlength="10" value="<?= Helper::old('pincode') ?>" placeholder="e.g. 411001">
                    </div>
                </div>

                <!-- STANDARD SCHOOL STUDENT SPECIFIC FIELDS -->
                <?php if ($type === 'student'): ?>
                    <div id="standardStudentFields">
                        <div class="form-row">
                            <div class="form-group">
                                <label>Gender</label>
                                <select name="gender" id="genderSelect">
                                    <option value="">— select —</option>
                                    <option value="male" <?= Helper::old('gender') === 'male' ? 'selected' : '' ?>>Male</option>
                                    <option value="female" <?= Helper::old('gender') === 'female' ? 'selected' : '' ?>>Female</option>
                                    <option value="other" <?= Helper::old('gender') === 'other' ? 'selected' : '' ?>>Other</option>
                                    <option value="prefer_not_to_say" <?= Helper::old('gender') === 'prefer_not_to_say' ? 'selected' : '' ?>>Prefer not to say</option>
                                </select>
                            </div>
                            <div class="form-group">
                                <label>Age *</label>
                                <input type="number" name="age" id="ageInput" min="4" max="80"
                                       value="<?= Helper::old('age') ?>" required>
                            </div>
                        </div>

                        <div class="form-row">
                            <div class="form-group">
                                <label>School Board</label>
                                <select name="school_board" id="schoolBoardSelect">
                                    <option value="">— select —</option>
                                    <?php foreach (['CBSE','ICSE','State Board','IB','IGCSE','Other'] as $b): ?>
                                        <option value="<?= $b ?>" <?= Helper::old('school_board') === $b ? 'selected' : '' ?>><?= $b ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="form-group">
                                <label>Academic Year</label>
                                <input type="text" name="academic_year" placeholder="e.g. 2025-2026" value="<?= Helper::old('academic_year') ?>">
                            </div>
                        </div>

                        <div class="form-row">
                            <div class="form-group">
                                <label>Current Class / Grade *</label>
                                <select name="current_class" id="currentClassInput" required>
                                    <option value="">— select grade / class —</option>
                                    <option value="Kindergarten" <?= Helper::old('current_class') === 'Kindergarten' ? 'selected' : '' ?>>Kindergarten / Pre-K</option>
                                    <?php for ($g = 1; $g <= 12; $g++): ?>
                                        <?php $gVal = "Grade {$g}"; ?>
                                        <option value="<?= $gVal ?>" <?= Helper::old('current_class') === $gVal ? 'selected' : '' ?>><?= $gVal ?></option>
                                    <?php endfor; ?>
                                </select>
                            </div>
                            <div class="form-group" id="regNumberGroup">
                                <label>Registration Number *</label>
                                <input type="text" name="registration_number" id="regNumberInput" required value="<?= Helper::old('registration_number') ?>" placeholder="e.g. REG-2026-001">
                            </div>
                        </div>

                        <div class="form-group">
                            <label>Interests (comma separated)</label>
                            <input type="text" name="interests" value="<?= Helper::old('interests') ?>" placeholder="e.g. Maths, Chess, Drawing">
                        </div>

                        <div class="divider"></div>
                        <h3 style="font-size:1rem;margin-bottom:.5rem">Parent / Guardian</h3>

                        <div class="form-row">
                            <div class="form-group">
                                <label>Parent/Guardian Name *</label>
                                <input type="text" name="guardian_name" id="guardianNameInput" required value="<?= Helper::old('guardian_name') ?>">
                            </div>
                            <div class="form-group">
                                <label>Relationship *</label>
                                <select name="guardian_relationship" id="guardianRelSelect" required>
                                    <option value="">— select —</option>
                                    <?php foreach (['father'=>'Father','mother'=>'Mother','guardian'=>'Guardian','other'=>'Other'] as $k => $v): ?>
                                        <option value="<?= $k ?>" <?= Helper::old('guardian_relationship') === $k ? 'selected' : '' ?>><?= $v ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                        </div>

                        <div class="form-row">
                            <div class="form-group">
                                <label>Parent Phone *</label>
                                <input type="tel" name="guardian_phone" id="guardianPhoneInput" required value="<?= Helper::old('guardian_phone') ?>">
                            </div>
                            <div class="form-group">
                                <label>Parent Email</label>
                                <input type="email" name="guardian_email" value="<?= Helper::old('guardian_email') ?>">
                            </div>
                        </div>

                        <div class="form-row">
                            <div class="form-group">
                                <label>Parent Occupation</label>
                                <input type="text" name="guardian_occupation" value="<?= Helper::old('guardian_occupation') ?>">
                            </div>
                            <div class="form-group">
                                <label>Parent City</label>
                                <input type="text" name="guardian_city" value="<?= Helper::old('guardian_city') ?>">
                            </div>
                        </div>
                    </div>
                <?php else: ?>
                    <div class="form-row">
                        <div class="form-group">
                            <label>Expert Field *</label>
                            <input type="text" name="expert_field" required value="<?= Helper::old('expert_field') ?>" placeholder="e.g. Mathematics">
                        </div>
                        <div class="form-group">
                            <label>Years of Experience</label>
                            <input type="number" name="years_experience" min="0" max="60" value="<?= Helper::old('years_experience') ?>">
                        </div>
                    </div>

                    <div class="form-group">
                        <label>Additional Expertise</label>
                        <input type="text" name="additional_expertise" value="<?= Helper::old('additional_expertise') ?>" placeholder="e.g. Abacus, Vedic Maths">
                    </div>

                    <div class="form-group">
                        <label>Short Bio</label>
                        <textarea name="bio" rows="3" placeholder="A one or two line description about you."><?= Helper::old('bio') ?></textarea>
                    </div>
                <?php endif; ?>

                <!-- Legal Compliance & Consents (No Dark Patterns — Unchecked by Default) -->
                <div style="background:var(--surface-2, #F8FAFC); border:1px solid var(--border, #E2E8F0); border-radius:10px; padding:16px 18px; margin:20px 0 16px;">
                    <div style="font-size:12px; font-weight:800; text-transform:uppercase; letter-spacing:0.05em; color:var(--text-muted, #64748B); margin-bottom:12px;">
                        Consent &amp; Legal Agreements
                    </div>

                    <!-- 1. Mandatory Terms & Privacy Policy Checkbox -->
                    <div style="display:flex; align-items:flex-start; gap:10px; margin-bottom:12px;">
                        <input type="checkbox" name="accept_terms" id="acceptTermsInput" value="1" required style="width:18px; height:18px; margin-top:2px; accent-color:var(--il-brand, #7C2D5C); cursor:pointer;">
                        <label for="acceptTermsInput" style="font-size:13px; line-height:1.5; color:var(--text-main, #0F172A); cursor:pointer; margin:0;">
                            I have read, understood, and agree to the 
                            <a href="/terms" target="_blank" style="color:var(--il-brand, #7C2D5C); font-weight:700; text-decoration:underline;">Terms of Service</a>, 
                            <a href="/privacy" target="_blank" style="color:var(--il-brand, #7C2D5C); font-weight:700; text-decoration:underline;">Privacy Policy</a>, and 
                            <a href="/refund-policy" target="_blank" style="color:var(--il-brand, #7C2D5C); font-weight:700; text-decoration:underline;">Cancellation &amp; Refund Policy</a>. <span style="color:#DC2626;">*</span>
                        </label>
                    </div>

                    <?php if ($type === 'student'): ?>
                        <!-- 2. Mandatory Parental Consent for Minors (DPDP Act 2023) -->
                        <div style="display:flex; align-items:flex-start; gap:10px; margin-bottom:12px;">
                            <input type="checkbox" name="parent_consent" id="parentConsentInput" value="1" required style="width:18px; height:18px; margin-top:2px; accent-color:var(--il-brand, #7C2D5C); cursor:pointer;">
                            <label for="parentConsentInput" style="font-size:13px; line-height:1.5; color:var(--text-main, #0F172A); cursor:pointer; margin:0;">
                                <strong>Parent / Guardian Consent:</strong> As parent or legal guardian, I give verifiable consent to the collection and educational processing of this student's data in accordance with the <em>Digital Personal Data Protection Act (DPDP 2023)</em>. <span style="color:#DC2626;">*</span>
                            </label>
                        </div>
                    <?php endif; ?>

                    <!-- 3. Separate, Optional Marketing Consent -->
                    <div style="display:flex; align-items:flex-start; gap:10px;">
                        <input type="checkbox" name="marketing_consent" id="marketingConsentInput" value="1" <?= Helper::old('marketing_consent') ? 'checked' : '' ?> style="width:18px; height:18px; margin-top:2px; accent-color:var(--il-brand, #7C2D5C); cursor:pointer;">
                        <label for="marketingConsentInput" style="font-size:12.5px; line-height:1.45; color:var(--text-muted, #64748B); cursor:pointer; margin:0;">
                            (Optional) Send me periodic educational resources, competition updates, and platform newsletters. You can unsubscribe at any time with 1-click.
                        </label>
                    </div>
                </div>

                <button type="submit" id="submitBtn" class="btn btn-primary btn-block btn-lg mt-2"<?= !$schools ? ' disabled' : '' ?>>
                    Create Account
                </button>
            </form>

            <p class="auth-switch">
                <?php if ($type === 'student'): ?>
                    Are you a teacher? <a href="/register?type=teacher">Register here</a>
                <?php else: ?>
                    Are you a student? <a href="/register?type=student">Register here</a>
                <?php endif; ?>
            </p>
        </div>
    </div>
</section>

<script>
document.addEventListener('DOMContentLoaded', function() {
    const schoolSelect = document.getElementById('schoolSelect');
    const standardNotice = document.getElementById('standardNotice');
    const aiverseNotice = document.getElementById('aiverseNotice');
    const standardStudentFields = document.getElementById('standardStudentFields');
    const districtInput = document.getElementById('districtInput');
    const pincodeInput = document.getElementById('pincodeInput');
    const submitBtn = document.getElementById('submitBtn');

    // Required inputs for standard student registration
    const stdInputs = [
        document.getElementById('ageInput'),
        document.getElementById('currentClassInput'),
        document.getElementById('guardianNameInput'),
        document.getElementById('guardianRelSelect'),
        document.getElementById('guardianPhoneInput')
    ].filter(Boolean);

    function updateFormMode() {
        if (!schoolSelect) return;
        const opt = schoolSelect.options[schoolSelect.selectedIndex];
        const isAiverse = opt && (opt.getAttribute('data-is-aiverse') === '1' || opt.text.toUpperCase().includes('AIVERSE'));
        const isQuizWiz = opt && opt.text.toUpperCase().includes('QUIZWIZ');
        const isMathAI  = opt && opt.text.toUpperCase().replace(/\./g, '').includes('MATHAI');
        const regGroup = document.getElementById('regNumberGroup');
        const regInput = document.getElementById('regNumberInput');

        if (regGroup && regInput) {
            if (isAiverse || isQuizWiz || isMathAI) {
                regGroup.style.display = 'none';
                regInput.removeAttribute('required');
            } else {
                regGroup.style.display = '';
                regInput.setAttribute('required', 'required');
            }
        }

        if (isAiverse) {
            if (aiverseNotice) aiverseNotice.style.display = 'block';
            if (standardNotice) standardNotice.style.display = 'none';
            if (standardStudentFields) standardStudentFields.style.display = 'none';

            // Remove standard student requirements
            stdInputs.forEach(el => el.removeAttribute('required'));

            // Enforce AIVERSE requirements
            if (districtInput) districtInput.setAttribute('required', 'required');
            if (pincodeInput) pincodeInput.setAttribute('required', 'required');

            if (submitBtn) submitBtn.textContent = '🚀 Join AIVERSE';
        } else {
            if (aiverseNotice) aiverseNotice.style.display = 'none';
            if (standardNotice) standardNotice.style.display = 'block';
            if (standardStudentFields) standardStudentFields.style.display = 'block';

            // Restore standard requirements
            stdInputs.forEach(el => el.setAttribute('required', 'required'));
            if (districtInput) districtInput.removeAttribute('required');
            if (pincodeInput) pincodeInput.removeAttribute('required');

            if (submitBtn) submitBtn.textContent = 'Create Account';
        }
    }

    if (schoolSelect) {
        schoolSelect.addEventListener('change', updateFormMode);
        updateFormMode();
    }
});
</script>
<?php require \App\Helper::view('layouts/footer.php'); ?>