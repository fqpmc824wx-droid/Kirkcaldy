<?php
declare(strict_types=1);

/** Web installer front controller (/install/). Locks itself after the first successful install. */

// KD_APP_DIR is honoured only by the local php -S server (dev, tests), never under the web server (V46).
$appDir = (PHP_SAPI === 'cli-server' ? getenv('KD_APP_DIR') : false) ?: dirname(__DIR__, 2) . '/app';
require $appDir . '/bootstrap.php';

KD\Install\Installer::handle(KD\Core\Http\Request::fromGlobals())->send();
