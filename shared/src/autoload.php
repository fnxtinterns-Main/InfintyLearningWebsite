<?php
declare(strict_types=1);

// Load Composer's autoloader FIRST so PHPMailer, FPDF, FPDI etc. are available.
$composerAutoload = BASE_PATH . '/vendor/autoload.php';
if (is_file($composerAutoload)) {
    require_once $composerAutoload;
}

// Custom autoloader for App\* classes across modular folders (shared, aiverse, quizwiz, chess, futurenxt, infinity).
spl_autoload_register(function (string $class): void {
    $prefix = 'App\\';
    if (strncmp($class, $prefix, strlen($prefix)) !== 0) return;

    $relative = substr($class, strlen($prefix));
    $repoRoot = defined('REPO_ROOT') ? REPO_ROOT : dirname(__DIR__, 2);

    if (strncmp($relative, 'Chess\\', 6) === 0) {
        $file = $repoRoot . '/chess/src/' . str_replace('\\', '/', substr($relative, 6)) . '.php';
        if (file_exists($file)) { require $file; return; }
    }

    if (strncmp($relative, 'FutureNxt\\', 10) === 0) {
        $file = $repoRoot . '/futurenxt/src/' . str_replace('\\', '/', substr($relative, 10)) . '.php';
        if (file_exists($file)) { require $file; return; }
    }

    $relPath = str_replace('\\', '/', $relative) . '.php';
    foreach (['shared/src/', 'aiverse/src/', 'quizwiz/src/', 'infinity/src/'] as $dir) {
        $file = $repoRoot . '/' . $dir . $relPath;
        if (file_exists($file)) { require $file; return; }
    }
});

require_once APP_PATH . '/Env.php';
\App\Env::load();
require_once APP_PATH . '/Helper.php';