<?php
declare(strict_types=1);

namespace KD\Core\Http;

/** Problem codes and their default titles (CONTRACT.md §3 lists them all). */
final class Problems
{
    public const TITLES = [
        // 400
        'bad_request' => 'Bad request',
        'invalid_json' => 'Invalid JSON',
        'validation_failed' => 'Some details need fixing',
        // 401
        'unauthenticated' => 'Please sign in',
        'session_expired' => 'Your session has ended. Please sign in again.',
        'idle_locked' => 'Locked after 30 minutes. Enter your password to carry on.',
        'mfa_required' => 'Enter the 6-digit code from your authenticator app',
        'bad_credentials' => 'Email or password not right',
        'bad_code' => 'That code didn\'t work',
        'token_invalid' => 'API token not valid',
        // 403
        'forbidden' => 'You can\'t do that',
        'csrf_failed' => 'Security check failed. Reload the page.',
        'signature_failed' => 'Signature check failed.',
        'origin_failed' => 'Security check failed. Reload the page.',
        'reauth_required' => 'Enter your password or code to carry on',
        'totp_setup_required' => 'Set up your authenticator app first',
        'scope_missing' => 'This token can\'t do that',
        'https_required' => 'HTTPS only',
        'already_installed' => 'Already installed',
        'account_locked' => 'Too many tries. Try again in 15 minutes, or ask Hamza.',
        'account_inactive' => 'This login has been turned off. Ask Hamza.',
        'ask_owner' => 'Ask Hamza',
        // 404/405
        'not_found' => 'Not found',
        'method_not_allowed' => 'Method not allowed',
        'invite_invalid' => 'This link has expired or was already used. Ask Hamza for a new one.',
        // 409
        'version_conflict' => 'Someone else just updated this',
        'idempotency_conflict' => 'Idempotency-Key reused with a different request',
        'lock_held' => 'Someone else is on this call',
        'duplicate' => 'Already exists',
        'signed_in_here' => 'Someone is signed in here',
        // 413/415
        'too_large' => 'Too large',
        'unsupported_media_type' => 'Send JSON',
        // 422 house rules
        'stop_on' => 'Stop is on',
        'outside_window' => 'Outside calling hours',
        'text_already_used' => 'The one text has already been used',
        'landline' => 'Landline: no WhatsApp or text',
        'paused' => 'Claude messages are paused',
        'cooloff' => 'Contacted in the last 3 hours',
        'sunday' => 'No follow-ups on Sundays',
        'tries_exhausted' => 'Already tried twice today',
        'not_allowed_now' => 'Not allowed right now',
        'weak_password' => 'Choose a stronger password',
        'undo_expired' => 'Too late to undo',
        'undo_claude_acted' => 'Too late to undo: Claude has already acted',
        'text_blocked' => 'This text can\'t go',
        'text_cap' => 'Texts limit reached',
        'sending_off' => 'Sending from the app is off',
        'meta_refused' => 'Meta refused that',
        // 429/5xx
        'rate_limited' => 'Too many requests. Try again shortly.',
        'not_implemented' => 'Not built yet',
        'not_installed' => 'The tracker is not installed yet',
        'busy' => 'Busy: try again in a few seconds',
        'meta_unavailable' => 'Can\'t reach Meta right now',
        'updating' => 'Updating',
        'server_error' => 'Something went wrong. Try again.',
    ];

    public static function title(string $code, int $status): string
    {
        return self::TITLES[$code] ?? ($status >= 500 ? 'Server error' : 'Request failed');
    }
}
