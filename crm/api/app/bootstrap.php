<?php
declare(strict_types=1);

/**
 * Lead Desk bootstrap. Every entry point (api/index.php, install/index.php,
 * d/index.php, migrate.php, cron.php, tests) requires this file first.
 *
 * Layout on the server (DESIGN.md §13):
 *   domains/team.kirkcaldydental.co.uk/
 *     public_html/   (web root: front controllers + static front end)
 *     app/           (this directory: PHP source, never web-reachable)
 *     config/        (secret.php, chmod 600)
 *     storage/       (logs, no patient values)
 */

if (PHP_VERSION_ID < 80200) {
    http_response_code(500);
    echo "PHP 8.2 or newer is required.\n";
    exit(1);
}

define('KD_APP_DIR', __DIR__);
define('KD_ROOT_DIR', dirname(__DIR__));
define('KD_VERSION', '1.0.0-foundation');

// All internal maths in UTC; Europe/London only for display and calling-window rules.
date_default_timezone_set('UTC');
ini_set('display_errors', '0');
ini_set('log_errors', '1');
mb_internal_encoding('UTF-8');

spl_autoload_register(static function (string $class): void {
    if (!str_starts_with($class, 'KD\\')) {
        return;
    }
    $rel = str_replace('\\', '/', substr($class, 3));
    $file = KD_APP_DIR . '/src/' . $rel . '.php';
    if (is_file($file)) {
        require $file;
    }
});

KD\Core\Config::boot();

// Under the web server, PHP's own errors (fatal errors, warnings) go to storage/logs/php-error.log, outside the web
// root (V20; .user.ini says the same). The command line (cron, migrate, tests) keeps printing them. Stack traces
// never carry argument values.
if (PHP_SAPI !== 'cli' && PHP_SAPI !== 'phpdbg') {
    ini_set('error_log', KD\Core\Config::storageDir() . '/logs/php-error.log');
}
ini_set('zend.exception_ignore_args', '1');
