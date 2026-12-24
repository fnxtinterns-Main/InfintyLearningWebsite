<?php $pageTitle = 'Page not found — Infinity Learning'; require \App\Helper::view('layouts/header.php'); ?>
<section class="section text-center">
    <img src="/assets/img/oldman.png" alt="" style="max-height:180px;margin-bottom:1rem;opacity:.85"
         onerror="this.style.display='none'">
    <h1 style="font-size:3rem;letter-spacing:-.04em">404</h1>
    <p class="muted mb-3">Hmm, that page took an infinite detour.</p>
    <a href="/" class="btn btn-primary">Back to home</a>
</section>
<?php require \App\Helper::view('layouts/footer.php'); ?>