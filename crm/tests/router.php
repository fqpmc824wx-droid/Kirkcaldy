<?php
declare(strict_types=1);

/**
 * LOCAL TESTING ONLY. A php -S router that serves a STAGED Hostinger layout exactly as
 * public_html/.htaccess (and public_html/api/.htaccess) would:
 *
 *   <root>/public_html/   index.html assets/ api/index.php d/index.php install/ sw.js manifest.webmanifest .htaccess …
 *   <root>/app/ <root>/config/ <root>/storage/   (next to public_html, never inside it)
 *
 *   KD_INSTALL_ENV=test php -S 127.0.0.1:8095 -t <root>/public_html crm/tests/router.php
 *
 * Unlike api/dev/router.php (which serves the repo's api/public_html + web/dist), this one only
 * sees the staged public_html, and the front controllers find ../app and ../config by themselves,
 * so the acceptance run exercises the real layout: no KD_CONFIG_DIR / KD_APP_DIR overrides.
 *
 * What it mirrors from .htaccess:
 *   - dotfiles denied (except .well-known), PHP other than the three front controllers denied
 *   - /api/* → api/index.php, /d/{10} → d/index.php, /install → install/index.php,
 *     /login, /invite/{token} → index.html (/h removed, V1.2 C9)
 *   - FilesMatch deny list (sql, log, ini, md, json, map, txt …), robots.txt allowed
 *   - Options -Indexes (a directory without index.html is 403)
 *   - "Header set" security headers on everything (they REPLACE PHP's identical ones), the
 *     JSON-only CSP + no-store under /api/, no-cache for the app shell, immutable for hashed assets
 *   - the mod_mime types for .webmanifest, .woff2 and .js
 * What it can't mirror: the HTTPS redirect (php -S has no TLS). api/tests/apache_check.php and
 * web/tests/apache-static.mjs cover that under real Apache with TLS.
 */

$root = rtrim((string)($_SERVER['DOCUMENT_ROOT'] ?? ''), '/');
if ($root === '' || !is_file($root . '/api/index.php')) {
    http_response_code(500);
    header('Content-Type: text/plain');
    echo "Start php -S with -t <staged>/public_html\n";
    return true;
}
$uri = (string)($_SERVER['REQUEST_URI'] ?? '/');
$path = rawurldecode((string)(parse_url($uri, PHP_URL_PATH) ?? '/'));

const PAGE_CSP = "default-src 'self'; img-src 'self' data:; style-src 'self'; script-src 'self'; connect-src 'self'; font-src 'self'; manifest-src 'self'; worker-src 'self'; frame-ancestors 'none'; form-action 'self'; base-uri 'none'; object-src 'none'";
const API_CSP = "default-src 'none'; frame-ancestors 'none'; base-uri 'none'; form-action 'none'";

/** The root .htaccess "Header set" block (+ api/.htaccess under /api/). Applied last, so it replaces PHP's. */
$htHeaders = static function (string $path, ?string $file = null): void {
    $isApi = $path === '/api' || str_starts_with($path, '/api/');
    header('Content-Security-Policy: ' . ($isApi ? API_CSP : PAGE_CSP));
    header('Strict-Transport-Security: max-age=31536000');
    header('Referrer-Policy: no-referrer');
    header('X-Content-Type-Options: nosniff');
    header('X-Frame-Options: DENY');
    header('Permissions-Policy: camera=(), microphone=(), geolocation=(), payment=(), usb=()');
    header('X-Robots-Tag: noindex, nofollow');
    header('Cross-Origin-Opener-Policy: same-origin');
    header('Cross-Origin-Resource-Policy: same-origin');
    header_remove('X-Powered-By');
    if ($isApi) {
        header('Cache-Control: no-store');
    } elseif ($file !== null) {
        $base = basename($file);
        if (in_array($base, ['index.html', 'sw.js', 'manifest.webmanifest'], true)) {
            header('Cache-Control: no-cache');
        } elseif (preg_match('/-[A-Za-z0-9_-]{8,}\.(js|css|woff2)$/', $base)) {
            header('Cache-Control: public, max-age=31536000, immutable');
        }
    }
};
$deny = static function () use ($path, $htHeaders): bool {
    http_response_code(403);
    header('Content-Type: text/html; charset=iso-8859-1');
    $htHeaders($path);
    echo "<!DOCTYPE HTML PUBLIC \"-//IETF//DTD HTML 2.0//EN\"><html><head><title>403 Forbidden</title></head><body><h1>Forbidden</h1></body></html>\n";
    return true;
};
$notFound = static function () use ($path, $htHeaders): bool {
    http_response_code(404);
    header('Content-Type: text/html; charset=iso-8859-1');
    $htHeaders($path);
    echo "<!DOCTYPE HTML PUBLIC \"-//IETF//DTD HTML 2.0//EN\"><html><head><title>404 Not Found</title></head><body><h1>Not Found</h1></body></html>\n";
    return true;
};

// RewriteRule (^|/)\.(?!well-known(/|$)) - [F,L]
if (preg_match('#(^|/)\.(?!well-known(/|$))#', $path)) {
    return $deny();
}
// No PHP file is reachable except the three front controllers.
if (preg_match('/\.(php\d?|phtml|phar|inc)$/i', $path) && !preg_match('#^/(api|d|install)/index\.php$#', $path)) {
    return $deny();
}

$run = static function (string $rel) use ($root, $path, $htHeaders): bool {
    $file = $root . $rel;
    $_SERVER['SCRIPT_FILENAME'] = $file;
    $_SERVER['SCRIPT_NAME'] = $rel;
    $_SERVER['PHP_SELF'] = $rel;
    // Apache's "Header set" runs after the handler: register it to run when PHP sends its headers.
    header_register_callback(static fn() => $htHeaders($path));
    chdir(dirname($file));
    require $file;
    return true;
};

// The API, the self-serve page and the installer.
if ($path === '/api' || str_starts_with($path, '/api/')) {
    return $run('/api/index.php');
}
if (preg_match('#^/d/[A-Za-z0-9]{10}/?$#', $path) || $path === '/d/index.php') {
    return $run('/d/index.php');
}
if ($path === '/install' || $path === '/install/' || $path === '/install/index.php') {
    return $run('/install/index.php');
}
// Path routes of the single-page app.
if (preg_match('#^/(login|invite/[A-Za-z0-9_-]+)/?$#', $path)) {
    $path = '/index.html';
}
// DirectoryIndex index.html, Options -Indexes.
$file = $root . $path;
if (is_dir($file)) {
    if (is_file(rtrim($file, '/') . '/index.html')) {
        $file = rtrim($file, '/') . '/index.html';
    } else {
        return $deny();
    }
}
// <FilesMatch> deny list (robots.txt re-allowed).
if (preg_match('/\.(sql|log|ini|sh|bak|old|orig|swp|dist|lock|md|env|ya?ml|map|json|phar|inc|tmp|txt)$/i', basename($file)) && basename($file) !== 'robots.txt') {
    return $deny();
}
$real = realpath($file);
if ($real === false || !is_file($real) || !str_starts_with($real, realpath($root) . '/')) {
    return $notFound();
}
$types = [
    'html' => 'text/html; charset=utf-8', 'js' => 'text/javascript', 'mjs' => 'text/javascript',
    'css' => 'text/css', 'svg' => 'image/svg+xml', 'png' => 'image/png', 'webp' => 'image/webp', 'ico' => 'image/x-icon',
    'woff2' => 'font/woff2', 'webmanifest' => 'application/manifest+json', 'txt' => 'text/plain',
];
$ext = strtolower(pathinfo($real, PATHINFO_EXTENSION));
header('Content-Type: ' . ($types[$ext] ?? 'application/octet-stream'));
header('Content-Length: ' . filesize($real));
$htHeaders($path, $real);
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'HEAD') {
    readfile($real);
}
return true;
