<?php
declare(strict_types=1);

/** Web installer front controller (/install/). Locks itself after the first successful install. */

$appDir = getenv('KD_APP_DIR') ?: dirname(__DIR__, 2) . '/app';
require $appDir . '/bootstrap.php';

KD\Install\Installer::handle(KD\Core\Http\Request::fromGlobals())->send();
