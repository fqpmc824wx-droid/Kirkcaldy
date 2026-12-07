<?php
declare(strict_types=1);

/**
 * LOCAL DEVELOPMENT ONLY. A router for PHP's built-in server that behaves like
 * public_html/.htaccess (routing, denies, security headers), so the front end,
 * the tests and Playwright can run without Apache/LiteSpeed:
 *
 *   KD_CONFIG_DIR=/path/to/dev-config php -S 127.0.0.1:8080 api/dev/router.php
 *
 * Static files are served from api/public_html, then from the front-end build
 * (KD_WEB_DIST, default crm/web/dist). Never deploy this file.
 */

$root = dirname(__DIR__) . '/public_html';
$dist = getenv('KD_WEB_DIST') ?: dirname(__DIR__, 2) . '/web/dist';
$uri = (string)($_SERVER['REQUEST_URI'] ?? '/');
$path = rawurldecode((string)(parse_url($uri, PHP_URL_PATH) ?? '/'));

$csp = "default-src 'self'; img-src 'self' data:; style-src 'self'; script-src 'self'; connect-src 'self'; font-src 'self'; manifest-src 'self'; worker-src 'self'; frame-ancestors 'none'; form-action 'self'; base-uri 'none'; object-src 'none'";
$deny = static function (): bool {
    http_response_code(403);
    header('Content-Type: text/plain');
    echo "Forbidden\n";
    return true;
};

// Dotfiles, and file types .htaccess denies.
if (preg_match('#(^|/)\.(?!well-known(/|$))#', $path) || (preg_match('/\.(sql|log|ini|sh|bak|old|orig|swp|dist|lock|md|env|ya?ml|map|json|phar|inc|tmp|txt)$/i', $path) && $path !== '/robots.txt')) {
    return $deny();
}
// PHP other than the three front controllers.
if (preg_match('/\.(php\d?|phtml|phar)$/i', $path) && !preg_match('#^/(api|d|install)/index\.php$#', $path)) {
    return $deny();
}

$run = static function (string $file): bool {
    $_SERVER['SCRIPT_FILENAME'] = $file;
    $_SERVER['SCRIPT_NAME'] = substr($file, strlen(dirname(__DIR__) . '/public_html'));
    chdir(dirname($file));
    require $file;
    return true;
};

if ($path === '/api' || str_starts_with($path, '/api/')) {
    return $run($root . '/api/index.php');
}
if (preg_match('#^/d/[A-Za-z0-9]{10}/?$#', $path)) {
    return $run($root . '/d/index.php');
}
if ($path === '/install' || $path === '/install/' || $path === '/install/index.php') {
    return $run($root . '/install/index.php');
}
if (preg_match('#^/(login|invite/[A-Za-z0-9_-]+)/?$#', $path) || $path === '/') { // no /h since V1.2 C9
    $path = '/index.html';
}

foreach ([$root, $dist] as $base) {
    $file = realpath($base . $path);
    if ($file !== false && is_file($file) && str_starts_with($file, realpath($base) . '/')) {
        $types = [
            'html' => 'text/html; charset=utf-8', 'js' => 'text/javascript', 'mjs' => 'text/javascript',
            'css' => 'text/css', 'svg' => 'image/svg+xml', 'png' => 'image/png', 'webp' => 'image/webp',
            'ico' => 'image/x-icon', 'woff2' => 'font/woff2', 'webmanifest' => 'application/manifest+json',
            'txt' => 'text/plain',
        ];
        $ext = strtolower(pathinfo($file, PATHINFO_EXTENSION));
        header('Content-Type: ' . ($types[$ext] ?? 'application/octet-stream'));
        header("Content-Security-Policy: $csp");
        header('Referrer-Policy: same-origin');
        header('X-Content-Type-Options: nosniff');
        header('X-Frame-Options: DENY');
        header('Permissions-Policy: camera=(), microphone=(), geolocation=(), payment=(), usb=()');
        header('X-Robots-Tag: noindex, nofollow');
        header('Cache-Control: ' . (in_array(basename($file), ['index.html', 'sw.js', 'manifest.webmanifest'], true) ? 'no-cache' : 'public, max-age=60'));
        readfile($file);
        return true;
    }
}

http_response_code(404);
header('Content-Type: text/plain');
header("Content-Security-Policy: $csp");
echo $path === '/index.html' ? "Front end not built yet (crm/web/dist/index.html missing).\n" : "Not found\n";
return true;
