<?php
declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');

$appRoot = is_dir(__DIR__ . '/../shared')
    ? __DIR__ . '/../shared'
    : (is_dir(__DIR__ . '/shared') ? __DIR__ . '/shared' : dirname(__DIR__) . '/shared');

$depsOk = is_file($appRoot . '/config/constants.php')
    && is_file($appRoot . '/src/autoload.php')
    && is_file($appRoot . '/vendor/autoload.php');

$dbOk = false;
if ($depsOk) {
    try {
        if (!defined('APP_ROOT')) define('APP_ROOT', $appRoot);
        require_once $appRoot . '/config/constants.php';
        require_once $appRoot . '/src/autoload.php';
        $pdo = \App\Database::connect();
        $dbOk = ((int)$pdo->query('SELECT 1')->fetchColumn() === 1);
        \App\DiscordNotifier::sendHealthAlert('MariaDB', 'critical', $dbOk ? 'Database connection restored' : 'Database connection failed', $dbOk);
    } catch (\Throwable $e) {
        error_log('Health check DB failure: ' . $e->getMessage());
        $dbOk = false;
        if (class_exists(\App\DiscordNotifier::class)) {
            \App\DiscordNotifier::sendHealthAlert('MariaDB', 'critical', 'Database connection failed', false, 'Health endpoint could not query MariaDB.');
        }
    }
}

$healthy = $depsOk && $dbOk;
http_response_code($healthy ? 200 : 503);
echo json_encode([
    'status' => $healthy ? 'ok' : 'degraded',
    'checks' => [
        'php'          => true,
        'dependencies' => $depsOk,
        'database'     => $dbOk,
    ],
    'timestamp' => gmdate('c'),
]);
