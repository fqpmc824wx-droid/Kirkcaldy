<?php
declare(strict_types=1);

/**
 * The one API front controller (DESIGN.md §13). Everything under /api/ is
 * rewritten here by public_html/.htaccess. The application code lives outside
 * the web root, in ../../app (override with the KD_APP_DIR environment variable).
 */

// KD_APP_DIR is honoured only by the local php -S server (dev, tests), never under the web server (V46).
$appDir = (PHP_SAPI === 'cli-server' ? getenv('KD_APP_DIR') : false) ?: dirname(__DIR__, 2) . '/app';
require $appDir . '/bootstrap.php';

KD\Core\Http\Kernel::handle(KD\Core\Http\Request::fromGlobals())->send();
// Work queued with Kernel::afterSend() runs once the response is finished (only the Meta webhook's optional
// inline processing uses it, and only where litespeed_finish_request / fastcgi_finish_request exist).
KD\Core\Http\Kernel::runAfterSend();
