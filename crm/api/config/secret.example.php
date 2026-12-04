<?php
/**
 * EXAMPLE ONLY. The web installer (/install/) writes the real config/secret.php
 * with freshly generated keys, chmod 600, outside public_html. Never commit the
 * real file; never reuse these placeholder values.
 *
 * Losing keys.enc makes every encrypted field (phone, email, DOB, first line,
 * notes) unreadable: keep an offline copy of secret.php somewhere safe (the
 * owner's password manager), not in Google Drive next to the backups.
 */
return [
    'env' => 'production',                       // production | dev | test
    'app_url' => 'https://team.kirkcaldydental.co.uk',
    'db' => [
        'host' => 'localhost',
        'port' => 3306,
        'name' => 'uXXXXXXXX_leaddesk',
        'user' => 'uXXXXXXXX_leaddesk',
        'pass' => 'CHANGE-ME',
    ],
    'keys' => [
        // 32 random bytes each, base64. php -r 'echo "base64:".base64_encode(random_bytes(32)), "\n";'
        'enc' => 'base64:REPLACE_WITH_32_RANDOM_BYTES_BASE64=====',
        'hmac' => 'base64:REPLACE_WITH_32_RANDOM_BYTES_BASE64=====',
    ],
    // Optional overrides (defaults in app/src/Core/Config.php):
    // 'session' => ['idle_minutes' => 30, 'absolute_hours' => 12],
    // 'login' => ['max_failures' => 5, 'window_minutes' => 15, 'lock_minutes' => 15, 'ip_max' => 20],
];
