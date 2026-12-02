<?php
declare(strict_types=1);

/**
 * Self-serve details page /d/{code} (DESIGN.md §4.15, §5.12). REST OF WEEK 1, not Monday.
 *
 * TODO(domain, week 1): look up link_token by SHA-256 of the code, rate-limit 10 tries per IP
 * per hour (KD\Core\RateLimiter), set opened_at, render the PHP form (no JS framework, no
 * third-party requests, first name only), and on POST store details as pending with
 * details_source = self_serve (R13). Wording: only "a new dental practice, opening soon" (never "NHS");
 * no date, no private treatment, no other practice or group.
 *
 * Until then every code gets one neutral page (it must pass HouseRules::check: test_70).
 */

// KD_APP_DIR is honoured only by the local php -S server (dev, tests), never under the web server (V46).
$appDir = (PHP_SAPI === 'cli-server' ? getenv('KD_APP_DIR') : false) ?: dirname(__DIR__, 2) . '/app';
require $appDir . '/bootstrap.php';

use KD\Core\Http\Request;
use KD\Core\Http\Response;
use KD\Core\Http\SecurityHeaders;

$req = Request::fromGlobals();
$res = Response::html('<!doctype html><html lang="en-GB"><head><meta charset="utf-8">'
    . '<meta name="viewport" content="width=device-width, initial-scale=1"><meta name="robots" content="noindex, nofollow">'
    . '<title>Kirkcaldy Dental &amp; Implant Clinic</title><link rel="stylesheet" href="/install/install.css"></head>'
    . '<body><main class="card"><p class="brand">Kirkcaldy Dental &amp; Implant Clinic</p>'
    . '<h1>A new dental practice, opening soon</h1>'
    . '<p>This link isn\'t working any more. To finish your place, ring us on 01592 214225 (calls only) or reply to our email.</p>'
    . '<p>23–25 Tolbooth Street, Kirkcaldy KY1 1RW</p></main></body></html>', 404);
SecurityHeaders::apply($res, $req, true);
$res->send();
