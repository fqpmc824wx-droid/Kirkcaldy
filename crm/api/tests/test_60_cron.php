<?php
declare(strict_types=1);

use KD\Core\Clock;
use KD\Core\Db;
use KD\Cron\Jobs;
use KD\Domain\CallingWindow;
use KDTest\Harness;

/** cron.php entry points and the clock-driven foundation rules (calling window, Claude heartbeat). */

test('cron.php daily runs, verifies the audit chain and purges old rows', static function (): void {
    $cmd = 'KD_CONFIG_DIR=' . escapeshellarg(Harness::$configDir) . ' KD_STORAGE_DIR=' . escapeshellarg(Harness::$storageDir)
        . ' ' . escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(Harness::$apiDir . '/app/cron.php') . ' daily --print 2>&1';
    exec($cmd, $out, $rc);
    eq(0, $rc, implode("\n", $out));
    $rep = json_decode(end($out), true);
    eq(true, $rep['audit_ok'], 'audit ok');
    ok(isset($rep['change_log_purged'], $rep['idempotency_purged']), 'purges ran');
    exec(str_replace(' daily ', ' minute ', $cmd), $out2, $rc2);
    eq(0, $rc2, implode("\n", $out2));
    exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(Harness::$apiDir . '/app/cron.php') . ' 2>&1', $o3, $rc3);
    eq(2, $rc3, 'usage error without a job name');
});

test('R17: no Claude run for 75 minutes in 07:00–22:00 raises one claude_down flag; a run closes it', static function (): void {
    Db::exec('DELETE FROM claude_run');
    // A cron run earlier in the suite (on the real clock) may already have raised one: start from none open.
    Db::exec("UPDATE flag SET resolved_at = NOW(3) WHERE kind = 'claude_down' AND resolved_at IS NULL");
    Db::insert('claude_run', ['public_id' => \KD\Core\Ulid::new(), 'started_at' => '2026-11-16 08:05:00.000', 'status' => 'ok']);
    Clock::set(new DateTimeImmutable('2026-11-16T09:00:00Z'));
    eq('ok', Jobs::claudeHeartbeat(), '55 minutes is fine');
    Clock::set(new DateTimeImmutable('2026-11-16T09:21:00Z'));
    eq('flag_raised', Jobs::claudeHeartbeat());
    eq('flag_open', Jobs::claudeHeartbeat(), 'no second flag');
    eq(1, (int)Db::val("SELECT COUNT(*) FROM flag WHERE kind = 'claude_down' AND resolved_at IS NULL"));
    Clock::set(new DateTimeImmutable('2026-11-16T23:30:00Z'));
    eq('quiet_hours', Jobs::claudeHeartbeat());
    Clock::set(null);
    // Claude checks in → the flag resolves itself.
    $c = new KDTest\Client();
    $c->sendOrigin = false;
    status(200, $c->post('/api/v1/runs', [], ['Authorization' => 'Bearer ' . Harness::$facts['claude_token'], 'Idempotency-Key' => 'run-start-heartbeat-1']));
    eq(0, (int)Db::val("SELECT COUNT(*) FROM flag WHERE kind = 'claude_down' AND resolved_at IS NULL"));
});

test('calling window is the server clock in Europe/London, 08:00–21:00, narrow-only', static function (): void {
    // 16 Nov is GMT; 1 Jul is BST (UTC+1).
    ok(!CallingWindow::isOpen(new DateTimeImmutable('2026-11-16T07:59:00Z')), '07:59 closed');
    ok(CallingWindow::isOpen(new DateTimeImmutable('2026-11-16T08:00:00Z')), '08:00 open');
    ok(CallingWindow::isOpen(new DateTimeImmutable('2026-11-16T20:59:00Z')), '20:59 open');
    ok(!CallingWindow::isOpen(new DateTimeImmutable('2026-11-16T21:00:00Z')), '21:00 closed');
    ok(CallingWindow::isOpen(new DateTimeImmutable('2027-07-01T07:00:00Z')), '08:00 BST open');
    ok(!CallingWindow::isOpen(new DateTimeImmutable('2027-07-01T20:00:00Z')), '21:00 BST closed');
    $s = CallingWindow::status(new DateTimeImmutable('2026-11-16T20:50:00Z'));
    ok($s['open'] && $s['warn'] && $s['minutes_left'] === 10, 'warn in the last 15 minutes');
    $s = CallingWindow::status(new DateTimeImmutable('2026-11-16T22:00:00Z'));
    eq('2026-11-17T08:00:00.000Z', $s['opens_at']);
    // Acceptance check 6: window narrowed to end at 08:31 → closed at 08:32.
    \KD\Domain\Settings::put('calling_window_end', '08:31');
    \KD\Domain\Settings::reset();
    ok(!CallingWindow::isOpen(new DateTimeImmutable('2026-11-16T08:32:00Z')), 'narrowed window closed at 08:32');
    \KD\Domain\Settings::put('calling_window_end', '25:00'); // a corrupt widening is clamped
    \KD\Domain\Settings::reset();
    ok(!CallingWindow::isOpen(new DateTimeImmutable('2026-11-16T21:30:00Z')), 'never past 21:00');
    \KD\Domain\Settings::put('calling_window_end', '21:00');
    \KD\Domain\Settings::reset();
});
