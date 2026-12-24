<?php
declare(strict_types=1);

if (!defined('REPO_ROOT'))   define('REPO_ROOT', dirname(__DIR__, 2));
if (!defined('BASE_PATH'))   define('BASE_PATH', dirname(__DIR__));
if (!defined('APP_PATH'))    define('APP_PATH', BASE_PATH . '/src');
if (!defined('VIEW_PATH'))   define('VIEW_PATH', BASE_PATH . '/views');
if (!defined('PUBLIC_PATH')) define('PUBLIC_PATH', REPO_ROOT . '/public_html');
if (!defined('UPLOAD_PATH')) define('UPLOAD_PATH', PUBLIC_PATH . '/uploads');

if (!defined('APP_NAME'))    define('APP_NAME', 'Infinity Learning');

if (!defined('ROLE_STUDENT')) define('ROLE_STUDENT', 'student');
if (!defined('ROLE_TEACHER')) define('ROLE_TEACHER', 'teacher');
if (!defined('ROLE_ADMIN'))   define('ROLE_ADMIN',   'admin');

if (!defined('STATUS_PENDING'))   define('STATUS_PENDING',   'pending');
if (!defined('STATUS_ACTIVE'))    define('STATUS_ACTIVE',    'active');
if (!defined('STATUS_SUSPENDED')) define('STATUS_SUSPENDED', 'suspended');
if (!defined('STATUS_REJECTED'))  define('STATUS_REJECTED',  'rejected');

if (!defined('ACTIVITY_CATEGORIES')) {
    define('ACTIVITY_CATEGORIES', [
        'creative'    => 'Creative',
        'academic'    => 'Academic',
        'sports'      => 'Sports',
        'cultural'    => 'Cultural',
        'technology'  => 'Technology',
        'competition' => 'Competition',
    ]);
}