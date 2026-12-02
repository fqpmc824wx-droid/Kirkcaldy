<?php
declare(strict_types=1);

namespace KD\Core\Http;

/**
 * Security headers (§10.3). .htaccess sets the same set for static files; PHP
 * sets them on everything it serves so they hold even if .htaccess headers are
 * not applied (e.g. php -S in dev).
 */
final class SecurityHeaders
{
    /** Page CSP from DESIGN.md §10.3 (installer, /d page, the SPA). */
    public const PAGE_CSP = "default-src 'self'; img-src 'self' data:; style-src 'self'; script-src 'self'; connect-src 'self'; font-src 'self'; manifest-src 'self'; worker-src 'self'; frame-ancestors 'none'; form-action 'self'; base-uri 'none'; object-src 'none'";

    /** JSON responses can't run anything at all. */
    public const API_CSP = "default-src 'none'; frame-ancestors 'none'; base-uri 'none'; form-action 'none'";

    public static function apply(Response $res, Request $req, bool $page = false): void
    {
        $h = [
            'Content-Security-Policy' => $page ? self::PAGE_CSP : self::API_CSP,
            'Referrer-Policy' => 'same-origin', // not no-referrer: with it, Chrome sends "Origin: null" on a form POST and the installer's origin check refuses it (2 Dec)
            'X-Content-Type-Options' => 'nosniff',
            'X-Frame-Options' => 'DENY',
            'Permissions-Policy' => 'camera=(), microphone=(), geolocation=(), payment=(), usb=()',
            'X-Robots-Tag' => 'noindex, nofollow',
            'Cross-Origin-Opener-Policy' => 'same-origin',
            'Cross-Origin-Resource-Policy' => 'same-origin',
            'Cache-Control' => 'no-store',
            'Pragma' => 'no-cache',
        ];
        if ($req->https) {
            $h['Strict-Transport-Security'] = 'max-age=31536000';
        }
        foreach ($h as $k => $v) {
            if (!isset($res->headers[$k])) {
                $res->headers[$k] = $v;
            }
        }
    }
}
