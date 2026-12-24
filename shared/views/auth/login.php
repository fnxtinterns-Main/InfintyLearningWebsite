<?php
use App\Helper;
use App\Session;

$host = strtolower(explode(':', $_SERVER['HTTP_HOST'] ?? '')[0]);
$isQuizWizHost = ($host === 'quizwiz.infintylearning.net');
$pageTitle = $isQuizWizHost ? 'Login — QuizWiz' : 'Login — Infinity Learning';
$error = Session::flash('error');
$success = Session::flash('success');
require \App\Helper::view('layouts/header.php');
?>
<section class="auth-split">
    <div class="auth-split-side">
        <div class="auth-split-side-inner">
            <a href="/" class="auth-split-brand">
                <?php if ($isQuizWizHost): ?>
                    <span class="brand-infinity">Quiz<span style="color:#FF7A18;">Wiz</span></span>
                    <span class="brand-learning">BY INFINITY LEARNING</span>
                <?php else: ?>
                    <span class="brand-infinity">Infinity</span>
                    <span class="brand-learning">L E A R N I N G</span>
                <?php endif; ?>
            </a>
            <h2><?= $isQuizWizHost ? 'Ready to compete? 🏆' : 'Welcome back 👋' ?></h2>
            <p class="auth-split-sub">
                <?= $isQuizWizHost
                    ? 'Sign in to join your scheduled QuizWiz slot, view leaderboards, and download certificates.'
                    : 'One login. Every subject, activity, certificate — and everyone in your school.' ?>
            </p>

            <ul class="auth-split-list">
                <?php if ($isQuizWizHost): ?>
                    <li><span class="feature-check">✓</span> Live timed QuizWiz competitions</li>
                    <li><span class="feature-check">✓</span> Daily quizzes &amp; brain puzzles</li>
                    <li><span class="feature-check">✓</span> Top-3 podium certificates &amp; prizes</li>
                <?php else: ?>
                    <li><span class="feature-check">✓</span> Track attendance and lessons</li>
                    <li><span class="feature-check">✓</span> Compete in school and global events</li>
                    <li><span class="feature-check">✓</span> Download achievements as PDFs</li>
                <?php endif; ?>
            </ul>

            <div class="auth-split-quote">
                "Our teachers save hours every week using Infinity Learning."
                <span class="muted">— Principal, City Public School</span>
            </div>
        </div>
    </div>

    <div class="auth-split-main">
        <div class="auth-card">
            <h2>Login</h2>
            <p class="muted" style="margin-bottom:1.25rem">Sign in to your account</p>

            <?php if ($success): ?>
                <div class="alert alert-success"><?= Helper::e($success) ?></div>
            <?php endif; ?>
            <?php if ($error): ?>
                <div class="alert alert-error"><?= Helper::e($error) ?></div>
            <?php endif; ?>

            <form method="post" action="/login-handler.php">
                <input type="hidden" name="csrf" value="<?= Helper::e(Session::csrfToken()) ?>">
                <div class="form-group">
                    <label>Email</label>
                    <input type="email" name="email" required autofocus
                           value="<?= Helper::old('email') ?>" placeholder="you@example.com">
                </div>
                <div class="form-group">
                    <div class="label-row">
                        <label>Password</label>
                        <a href="/forgot" class="label-hint">Forgot password?</a>
                    </div>
                    <input type="password" name="password" required placeholder="••••••••">
                </div>
                <label style="display:flex; align-items:center; gap:8px; font-size:13px; margin:-4px 0 14px; cursor:pointer;">
                    <input type="checkbox" name="remember_me" value="1" checked style="width:16px; height:16px; accent-color:var(--il-brand, #FF7A18);">
                    Remember me (stay signed in)
                </label>
                <button type="submit" class="btn btn-primary btn-block btn-lg">Login</button>
            </form>

            <p class="auth-switch">
                <?php if ($isQuizWizHost): ?>
                    New to QuizWiz? <a href="/register">Register here</a>.
                <?php else: ?>
                    New here? <a href="/register?type=student">Sign up as student</a> or <a href="/register?type=teacher">teacher</a>.
                <?php endif; ?>
            </p>
        </div>
    </div>
</section>
<?php require \App\Helper::view('layouts/footer.php'); ?>