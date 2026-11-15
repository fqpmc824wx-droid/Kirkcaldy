<?php
declare(strict_types=1);

/**
 * Static checks over the PHP source: syntax, SQL portability, the one-clock
 * rule, no outbound calls, and the owner's wording rule on seeded templates.
 */

$apiDir = dirname(__DIR__);
$phpFiles = static function () use ($apiDir): array {
    $out = [];
    foreach (['app', 'public_html', 'dev', 'config'] as $d) {
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator("$apiDir/$d", FilesystemIterator::SKIP_DOTS));
        foreach ($it as $f) {
            if ($f->getExtension() === 'php') {
                $out[] = $f->getPathname();
            }
        }
    }
    sort($out);
    return $out;
};
/** Code lines only: drop // and # comments and docblock lines. */
$codeLines = static function (string $file): array {
    $lines = [];
    foreach (file($file) ?: [] as $i => $line) {
        $t = ltrim($line);
        if (str_starts_with($t, '*') || str_starts_with($t, '/*') || str_starts_with($t, '//') || str_starts_with($t, '#')) {
            continue;
        }
        $lines[$i + 1] = $line;
    }
    return $lines;
};

test('every PHP file parses (php -l)', static function () use ($phpFiles): void {
    $bad = [];
    foreach ($phpFiles() as $f) {
        exec(escapeshellarg(PHP_BINARY) . ' -l ' . escapeshellarg($f) . ' 2>&1', $o, $rc);
        if ($rc !== 0) {
            $bad[] = $f;
        }
    }
    eq([], $bad, 'files with syntax errors');
});

test('tables `lead` and `user` are always back-quoted (LEAD is reserved in MySQL 8)', static function () use ($phpFiles, $codeLines): void {
    $bad = [];
    foreach ($phpFiles() as $f) {
        foreach ($codeLines($f) as $n => $line) {
            if (preg_match('/\b(FROM|JOIN|UPDATE|INTO|TABLE|REFERENCES)\s+(lead|user)\b(?!`)/i', $line)) {
                $bad[] = basename($f) . ":$n";
            }
        }
    }
    eq([], $bad, 'unquoted lead/user');
});

test('no NOW()/CURRENT_TIMESTAMP in SQL: time comes from Clock', static function () use ($phpFiles, $codeLines): void {
    $bad = [];
    foreach ($phpFiles() as $f) {
        foreach ($codeLines($f) as $n => $line) {
            // SQL NOW() in any case, but not Clock::now() / $x->now() / function now().
            if (preg_match('/(?<![:>\w])(?<!function )now\(\)|\b(CURRENT_TIMESTAMP|UTC_TIMESTAMP|SYSDATE\(|CURDATE\()/i', $line)) {
                $bad[] = basename($f) . ":$n";
            }
        }
    }
    eq([], $bad, 'SQL clock functions');
});

test('the app makes no outbound network calls (no SMS, no Dentally, no Gmail from code)', static function () use ($phpFiles, $codeLines, $apiDir): void {
    $bad = [];
    foreach ($phpFiles() as $f) {
        if (str_contains($f, '/tests/')) {
            continue;
        }
        foreach ($codeLines($f) as $n => $line) {
            if (preg_match('/\b(curl_init|fsockopen|stream_socket_client|mail\s*\()|file_get_contents\(\s*[\'"]https?:|api\.dentally|clicksend|twilio|graph\.facebook|gmail\.googleapis/i', $line)) {
                $bad[] = basename($f) . ":$n";
            }
        }
    }
    eq([], $bad, 'outbound calls');
});

test('seeded patient-facing wording passes the owner\'s 14 Nov rule', static function () use ($apiDir): void {
    // 0002: the approved Monday wording; 0007: the staff text templates X1–X6 (15 Nov).
    $src = file_get_contents("$apiDir/app/migrations/0002_seed.php") . file_get_contents("$apiDir/app/migrations/0007_staff_text_seed.php");
    preg_match_all('/\[\'([A-Z0-9_]+)\', \'(whatsapp|email|text_record|script|voicemail|answer|sms)\'.*?\n\s+"(.*?)"\],/s', $src, $m, PREG_SET_ORDER);
    ok(count($m) >= 34, 'found the seeded templates (' . count($m) . ')');
    ok(count(array_filter($m, static fn($x) => $x[2] === 'sms')) === 6, 'the six staff text templates');
    $banned = [
        'NHS patients welcome', 'taking on', 'accepting', 'registering', 'get you registered', 'register you',
        'limited places', 'limited spaces', 'first come', 'first served', 'find an NHS dentist', 'NHS waiting list',
        'guaranteed', 'text us', 'text me', 'send us a text', 'reply to our text', 'reply to this text', 'group',
    ];
    $months = '/\b(January|February|March|April|June|July|August|September|October|November|December|Jan|Feb|Mar|Apr|Jun|Jul|Aug|Sep|Sept|Oct|Nov|Dec|Monday|Tuesday|Wednesday|Thursday|Friday|Saturday|Sunday)\b|\b\d{1,2}(st|nd|rd|th)\b|\b20\d\d\b|£\s?\d/';
    $problems = [];
    foreach ($m as [, $key, $channel, $body]) {
        foreach ($banned as $b) {
            if (stripos($body, $b) !== false) {
                $problems[] = "$key: \"$b\"";
            }
        }
        if (preg_match($months, $body, $mm)) {
            $problems[] = "$key: date-like \"$mm[0]\"";
        }
        if (stripos($body, 'private') !== false && $key !== 'Q_PRIVATE') {
            $problems[] = "$key mentions private treatment";
        }
        if ($channel === 'sms' && (strlen($body) - strlen('{first}') + 12 > 160 || preg_match('/[^\x20-\x5F\x61-\x7E£]/u', $body) || preg_match('/register|limited|guarantee/i', $body))) {
            $problems[] = "$key: a staff text must fit one text (160 plain characters with a 12-letter name) and avoid register/limited/guarantee";
        }
        if (in_array($channel, ['whatsapp', 'email', 'text_record', 'sms'], true) && stripos($body, 'NHS') !== false
            && stripos($body, 'new NHS dental practice opening soon') === false) {
            $problems[] = "$key: NHS wording other than \"a new NHS dental practice, opening soon\"";
        }
    }
    eq([], $problems, 'wording problems');
});
