<?php
declare(strict_types=1);

namespace KD\Meta;

use KD\Core\Config;
use KD\Core\Http\HttpError;

/**
 * The send guard (META_INTEGRATION §7.4), checked on every POST to Graph:
 * - off production (env dev/test) nothing leaves the server: a POST may go only to the in-process fake or a
 *   loopback fake Graph server, whatever any switch says;
 * - in production it needs env = production and app_url's host = team.kirkcaldydental.co.uk, so a staging
 *   copy left at the default env is refused too;
 * - a message send (a path ending /messages: WhatsApp, Messenger, Instagram) also needs meta.send_live in
 *   secret.php, the owner's switches and the acceptance lock. Chats (Phase B/C) are not built, so in this
 *   build every message send is refused.
 * No build step, test or agent ever writes send_live = true.
 */
final class SendGuard
{
    public const PRODUCTION_HOST = 'team.kirkcaldydental.co.uk';

    /** @throws HttpError 422 sending_off */
    public static function check(string $purpose, string $pattern): void
    {
        if (str_ends_with($pattern, '/messages') || $purpose === 'message') {
            throw HttpError::rule('sending_off', 'Sending from the app is off.');
        }
        if (!in_array($purpose, ['config', 'capi'], true)) {
            throw HttpError::rule('sending_off', 'Sending from the app is off.');
        }
        if (Graph::isLocal()) {
            if (Config::isProduction()) {
                throw HttpError::rule('sending_off', 'Sending to Meta is off on this server.');
            }
            return; // the fake: nothing leaves the server
        }
        if (!self::productionHost()) {
            throw HttpError::rule('sending_off', 'Only the live Lead Desk (team.kirkcaldydental.co.uk) may send anything to Meta.');
        }
    }

    public static function productionHost(): bool
    {
        $host = strtolower((string)parse_url((string)Config::get('app_url', ''), PHP_URL_HOST));
        return Config::isProduction() && $host === self::PRODUCTION_HOST;
    }
}
