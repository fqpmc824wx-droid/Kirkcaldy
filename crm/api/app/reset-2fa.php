<?php
declare(strict_types=1);

/**
 * php app/reset-2fa.php <email> --yes
 *
 * The recovery script for a locked-out owner (security hardening B5, V35; DEPLOY "Lost the phone with the code"):
 * it removes that person's 6-digit code, any half-made set-up and their recovery codes, and signs out every session of
 * theirs. Their password is untouched. They then sign in with the password and set the code up again (an owner is
 * asked to at once while "Ask every owner for the code" is on). Audited as `totp_reset` by the system. CLI only:
 * run it from hPanel's cron as a one-off job, or over SSH. Without --yes it only says what it would do.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require __DIR__ . '/bootstrap.php';

use KD\Controllers\UsersController;
use KD\Core\Actor;
use KD\Core\Config;
use KD\Core\Db;

$email = mb_strtolower(trim((string)($argv[1] ?? '')));
$yes = in_array('--yes', array_slice($argv, 2), true);
if ($email === '' || str_starts_with($email, '-')) {
    fwrite(STDERR, "Usage: php app/reset-2fa.php <email> --yes\n");
    exit(2);
}
if (!Config::hasSecret()) {
    fwrite(STDERR, "Not installed yet.\n");
    exit(1);
}
// Test-only, like cron.php: KD_TEST_NOW moves the clock when secret.php says env dev/test with allow_time_travel.
$testNow = getenv('KD_TEST_NOW');
if (is_string($testNow) && $testNow !== '' && Config::get('allow_time_travel') && in_array(Config::env(), ['dev', 'test'], true)) {
    KD\Core\Clock::set(KD\Core\Clock::parseIso($testNow));
}
Actor::set(Actor::system());

$u = Db::one('SELECT * FROM `user` WHERE email = :e', ['e' => $email]);
if ($u === null) {
    fwrite(STDERR, "No login with that email.\n");
    exit(1);
}
$has = (int)$u['totp_enabled'] === 1 || $u['totp_pending_enc'] !== null || KD\Auth\RecoveryCodes::left((int)$u['id']) > 0;
if (!$has) {
    echo "{$u['name']} has no 6-digit code to reset. Nothing changed.\n";
    exit(0);
}
if (!$yes) {
    echo "This removes {$u['name']}'s 6-digit code and recovery codes and signs them out everywhere. Run again with --yes to do it.\n";
    exit(0);
}
$n = Db::tx(static fn() => UsersController::clear2fa($u, 'cli_reset_2fa'));
echo "Done. {$u['name']}'s 6-digit code is off and $n session(s) were signed out. Sign in with the password and set the code up again (My account).\n";
exit(0);
