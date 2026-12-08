<?php
declare(strict_types=1);

/**
 * Plain PHP test runner. No Composer, no PHPUnit.
 *
 *   php api/tests/run.php            all tests
 *   php api/tests/run.php audit      only files whose name contains "audit"
 *   KD_TEST_KEEP=1 php api/tests/run.php   keep the temp dir (server log, config)
 *
 * Needs a local MariaDB/MySQL; see api/README.md "Running the tests".
 * Synthetic data only: every phone number is in the Ofcom drama range
 * (07700 900xxx), every email ends in .test.
 */

use KDTest\Harness;

if (PHP_SAPI !== 'cli') {
    exit(1);
}

require __DIR__ . '/lib/Harness.php';

/** @var list<array{file:string,name:string,fn:callable}> */
$GLOBALS['__tests'] = [];
$GLOBALS['__file'] = '';

function test(string $name, callable $fn): void
{
    $GLOBALS['__tests'][] = ['file' => $GLOBALS['__file'], 'name' => $name, 'fn' => $fn];
}

final class TestFailure extends \Exception
{
}

function ok(bool $cond, string $msg = 'expected true'): void
{
    if (!$cond) {
        throw new TestFailure($msg);
    }
}

function eq(mixed $expected, mixed $actual, string $msg = ''): void
{
    if ($expected !== $actual) {
        throw new TestFailure(($msg !== '' ? "$msg: " : '') . 'expected ' . var_export($expected, true) . ', got ' . var_export($actual, true));
    }
}

function status(int $expected, \KDTest\Resp $r, ?string $code = null): void
{
    if ($r->status !== $expected || ($code !== null && $r->code() !== $code)) {
        throw new TestFailure("expected $expected" . ($code ? " $code" : '') . ", got $r");
    }
}

Harness::setup();
require dirname(__DIR__) . '/app/bootstrap.php';

$filter = $argv[1] ?? '';
$files = glob(__DIR__ . '/test_*.php') ?: [];
sort($files);
foreach ($files as $f) {
    $GLOBALS['__file'] = basename($f, '.php');
    require $f;
}

$pass = 0;
$fail = 0;
$failures = [];
$t0 = microtime(true);
try {
    Harness::startServer();
    foreach ($GLOBALS['__tests'] as $t) {
        if ($filter !== '' && !str_contains($t['file'], $filter) && !in_array($t['file'], ['test_10_installer'], true)) {
            continue;
        }
        $label = $t['file'] . ' › ' . $t['name'];
        $start = microtime(true);
        try {
            ($t['fn'])();
            $pass++;
            printf("  \033[32mPASS\033[0m %s (%d ms)\n", $label, (int)((microtime(true) - $start) * 1000));
        } catch (\Throwable $e) {
            $fail++;
            $msg = $e instanceof TestFailure ? $e->getMessage() : get_class($e) . ': ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine();
            $failures[] = "$label\n      $msg";
            printf("  \033[31mFAIL\033[0m %s\n      %s\n", $label, $msg);
        }
    }
} finally {
    Harness::cleanup();
}

printf("\n%d passed, %d failed in %.1f s\n", $pass, $fail, microtime(true) - $t0);
exit($fail === 0 ? 0 : 1);
