<?php
declare(strict_types=1);

/**
 * Every /api route. CONTRACT.md is the specification; keep the two in step.
 *
 * Routes marked 'todo' answer 501 not_implemented until the domain engineer
 * replaces the placeholder handler and deletes the 'todo' option. Search for
 * "TODO(domain)" to find them all. Option keys are documented in
 * KD\Core\Http\Router.
 *
 * Defaults: auth = session, states = ['active'], CSRF + Origin on every
 * unsafe method, no permission. Token routes: Bearer auth, scope check,
 * Idempotency-Key required on writes, no CSRF.
 */

use KD\Controllers\AdminController;
use KD\Controllers\AuthController;
use KD\Controllers\HomeController;
use KD\Controllers\MeController;
use KD\Controllers\MessageController;
use KD\Controllers\MetaAdminController;
use KD\Controllers\MetaWebhookController;
use KD\Controllers\PatientFileController;
use KD\Controllers\PeopleController;
use KD\Controllers\PrivacyController;
use KD\Controllers\QueueController;
use KD\Controllers\SyncController;
use KD\Controllers\SyncRunsController;
use KD\Controllers\UsersController;
use KD\Core\Clock;
use KD\Core\Config;
use KD\Core\Db;
use KD\Core\Http\Router;

return static function (Router $r): void {
    $todo = static fn() => null; // placeholder handler for TODO(domain) routes

    // ------------------------------------------------------------ system
    $r->get('/api/health', static fn() => [
        'ok' => true,
        'version' => KD_VERSION,
        'build' => KD_BUILD,
        'installed' => Config::hasSecret(),
        'time' => Clock::isoOf(Clock::now()),
    ], ['auth' => 'public']);

    // ------------------------------------------------------------ auth (CONTRACT §4)
    $r->post('/api/auth/login', [AuthController::class, 'login'], ['auth' => 'public']);
    $r->post('/api/auth/totp', [AuthController::class, 'totp'], ['states' => ['mfa_pending']]);
    $r->post('/api/auth/unlock', [AuthController::class, 'unlock'], ['idle_ok' => true, 'password_session' => true]);
    // With the 6-digit code on, only a code (or a recovery code) re-auths (B5, V36). Also open to a totp_setup session.
    $r->post('/api/auth/reauth', [AuthController::class, 'reauth'], ['states' => ['active', 'totp_setup'], 'password_session' => true]);
    $r->post('/api/auth/logout', [AuthController::class, 'logout'], ['states' => ['mfa_pending', 'totp_setup', 'active'], 'idle_ok' => true]);
    $r->get('/api/invite/{token}', [AuthController::class, 'inviteInfo'], ['auth' => 'public']);
    $r->post('/api/invite/{token}', [AuthController::class, 'inviteAccept'], ['auth' => 'public']);

    // ------------------------------------------------------------ me (CONTRACT §5)
    $r->get('/api/me', [MeController::class, 'show'], ['states' => ['mfa_pending', 'totp_setup', 'active'], 'idle_ok' => true, 'background' => true]);
    $r->post('/api/session/touch', [MeController::class, 'touch']);
    $r->post('/api/session/device', [MeController::class, 'device']);
    $r->post('/api/me/rules-ack', [MeController::class, 'rulesAck']);
    $r->post('/api/me/practice-card', [MeController::class, 'practiceCard']);
    $r->post('/api/me/password', [MeController::class, 'password'], ['password_session' => true]);
    $r->post('/api/me/totp/setup', [MeController::class, 'totpSetup'], ['states' => ['active', 'totp_setup'], 'password_session' => true]);
    $r->post('/api/me/totp/enable', [MeController::class, 'totpEnable'], ['states' => ['active', 'totp_setup'], 'password_session' => true]);
    $r->post('/api/me/totp/disable', [MeController::class, 'totpDisable'], ['password_session' => true]);
    $r->post('/api/me/recovery-codes', [MeController::class, 'recoveryCodes'], ['password_session' => true, 'reauth' => true]);
    $r->get('/api/me/sessions', [MeController::class, 'sessions']);
    $r->post('/api/me/sessions/revoke-others', [MeController::class, 'revokeOthers']);
    // TODO(domain) stretch: handset mode (§4.4.4)
    $r->get('/api/me/active', $todo, ['perm' => 'queue.claim', 'background' => true, 'todo' => 'handset: the person my laptop has locked (stretch)']);

    // ------------------------------------------------------------ team & logins (CONTRACT §6)
    $r->get('/api/users', [UsersController::class, 'index'], ['perm' => 'users.manage']);
    $r->post('/api/users', [UsersController::class, 'create'], ['perm' => 'users.manage', 'reauth' => true]);
    $r->patch('/api/users/{id}', [UsersController::class, 'update'], ['perm' => 'users.manage', 'reauth' => true]);
    $r->post('/api/users/{id}/link', [UsersController::class, 'link'], ['perm' => 'users.manage', 'reauth' => true]);
    // No-password device links (CONTRACT §2.2, 7.21–7.22). Signing a device out needs no re-auth (D-C, M30): it only
    // removes access, and it is the stolen-phone action.
    $r->get('/api/users/{id}/sessions', [UsersController::class, 'sessions'], ['perm' => 'users.manage']);
    $r->post('/api/users/{id}/sessions/{sid}/revoke', [UsersController::class, 'revokeSession'], ['perm' => 'users.manage']);
    $r->post('/api/users/{id}/sign-out-everywhere', [UsersController::class, 'signOutEverywhere'], ['perm' => 'users.manage']);
    $r->post('/api/users/{id}/unlock', [UsersController::class, 'unlock'], ['perm' => 'users.manage']);
    $r->post('/api/users/{id}/reset-2fa', [UsersController::class, 'reset2fa'], ['perm' => 'users.manage', 'reauth' => true]);
    $r->get('/api/shifts', [UsersController::class, 'shifts'], ['perm' => 'settings.read']);
    $r->put('/api/shifts/{id}', [UsersController::class, 'putShifts'], ['perm' => 'shifts.manage']);

    // ------------------------------------------------------------ audit, settings, Claude admin (CONTRACT §6)
    $r->get('/api/audit', [AdminController::class, 'audit'], ['perm' => 'audit.view']);
    $r->get('/api/audit/verify', [AdminController::class, 'verify'], ['perm' => 'audit.view']);
    $r->get('/api/settings', [AdminController::class, 'settings'], ['perm' => 'settings.read']);
    $r->patch('/api/settings', [AdminController::class, 'updateSettings'], ['perm' => 'settings.manage']);
    $r->get('/api/rules', static fn() => ['rules' => array_map(static fn($x) => [
        'key' => $x['rule_key'], 'name' => $x['name'], 'enabled' => (bool)$x['enabled'], 'locked' => (bool)$x['locked'],
        'runs' => $x['runs'], 'params' => $x['params_json'] === null ? null : json_decode((string)$x['params_json'], true),
    ], Db::all('SELECT * FROM rule ORDER BY locked DESC, LENGTH(rule_key), rule_key'))], ['perm' => 'settings.read']);
    $r->get('/api/claude/status', [AdminController::class, 'claudeStatus'], ['perm' => 'leads.read', 'background' => true]);
    $r->post('/api/claude/pause', [AdminController::class, 'pause'], ['perm' => 'claude.pause', 'reauth' => true]);
    $r->get('/api/claude/tokens', [AdminController::class, 'tokens'], ['perm' => 'api_tokens.manage']);
    $r->post('/api/claude/tokens', [AdminController::class, 'createToken'], ['perm' => 'api_tokens.manage', 'reauth' => true]);
    $r->post('/api/claude/tokens/{id}/rotate', [AdminController::class, 'rotateToken'], ['perm' => 'api_tokens.manage', 'reauth' => true]);
    $r->post('/api/claude/tokens/{id}/revoke', [AdminController::class, 'revokeToken'], ['perm' => 'api_tokens.manage', 'reauth' => true]);
    $r->get('/api/claude/calls', [AdminController::class, 'calls'], ['perm' => 'api_tokens.manage']);

    // ================================================================ staff screens (CONTRACT §8–§11)

    // home screens (CONTRACT §8)
    $r->get('/api/shell', [HomeController::class, 'shell'], ['perm' => 'leads.read', 'background' => true]);
    $r->get('/api/today', [HomeController::class, 'today'], ['perm' => 'leads.read']);
    $r->get('/api/overview', [HomeController::class, 'overview'], ['perm' => 'team.view_all']);
    $r->get('/api/my-day', [HomeController::class, 'myDay'], ['perm' => 'team.view_own']);
    $r->get('/api/team', [HomeController::class, 'team'], ['perm' => 'team.view_all']);
    $r->get('/api/numbers', [HomeController::class, 'numbers'], ['perm' => 'leads.read']);
    $r->get('/api/lists', [HomeController::class, 'lists'], ['perm' => 'leads.read']);
    $r->get('/api/flags', [HomeController::class, 'flags'], ['perm' => 'leads.read']);
    $r->post('/api/flags/{id}/resolve', [HomeController::class, 'resolveFlag'], ['perm' => 'flags.resolve_own']);

    // people and the person page (CONTRACT §9)
    // Search text never goes in an address (B4, V22: addresses land in the web server's access log and the browser
    // history): POST with a JSON body, CSRF and Origin checked like any write, never stored as an idempotent reply.
    // 'reads': the session's bulk-read bucket (B8, V38; ReadGuard). 'lead' / 'person': a single record, whose {id}
    // also counts toward the different-people limits (one person's page or Show is one person shown).
    $r->get('/api/people', [PeopleController::class, 'people'], ['perm' => 'leads.read', 'reads' => true]);
    $r->post('/api/people', [PeopleController::class, 'people'], ['perm' => 'leads.read', 'idem' => false, 'reads' => true]);
    $r->post('/api/search', [PeopleController::class, 'search'], ['perm' => 'leads.read', 'idem' => false, 'reads' => true]);
    $r->post('/api/leads', [PeopleController::class, 'create'], ['perm' => 'leads.write']);
    // Add someone's live duplicate check (V1.2 B2): POST so the number or email never lands in an address or a log.
    $r->post('/api/duplicate-check', [PeopleController::class, 'duplicateCheck'], ['perm' => 'leads.write', 'idem' => false, 'reads' => true]);
    $r->get('/api/leads/{id}', [PeopleController::class, 'show'], ['perm' => 'leads.read', 'reads' => 'lead']);
    $r->patch('/api/leads/{id}', [PeopleController::class, 'patch'], ['perm' => 'leads.write']);
    $r->post('/api/leads/{id}/stage', [PeopleController::class, 'stage'], ['perm' => 'leads.write']);
    $r->put('/api/leads/{id}/next-step', [PeopleController::class, 'nextStep'], ['perm' => 'leads.write']);
    $r->get('/api/callback-options', [PeopleController::class, 'callbackOptions'], ['perm' => 'leads.read']);
    $r->post('/api/leads/{id}/details', [PeopleController::class, 'details'], ['perm' => 'details.write']);
    $r->post('/api/leads/{id}/persons', [PeopleController::class, 'addPerson'], ['perm' => 'details.write']);
    // "Anyone else at home?" answered (0020): the household leaves the family call lists.
    $r->post('/api/leads/{id}/family-asked', [PeopleController::class, 'familyAsked'], ['perm' => 'details.write']);
    $r->patch('/api/persons/{id}', [PeopleController::class, 'patchPerson'], ['perm' => 'details.write']);
    $r->post('/api/persons/{id}/reveal', [PeopleController::class, 'reveal'], ['perm' => 'sensitive.reveal', 'reads' => 'person']);
    // Erase a person and give one person their data (B7, V21/V32): owner only, after a re-auth (PrivacyController).
    $r->post('/api/leads/{id}/erase', [PrivacyController::class, 'erase'], ['perm' => 'erase', 'reauth' => true]);
    $r->post('/api/persons/{id}/erase', [PrivacyController::class, 'erasePerson'], ['perm' => 'erase', 'reauth' => true]);
    $r->post('/api/leads/{id}/export', [PrivacyController::class, 'export'], ['perm' => 'export', 'reauth' => true]);
    $r->post('/api/leads/{id}/stop', [PeopleController::class, 'stop'], ['perm' => 'stop.set']);
    $r->post('/api/leads/{id}/unstop', [PeopleController::class, 'unstop'], ['perm' => 'stop.undo', 'reauth' => true]);
    $r->post('/api/leads/{id}/notes', [PeopleController::class, 'notes'], ['perm' => 'leads.write']);
    $r->post('/api/leads/{id}/questions', [PeopleController::class, 'questions'], ['perm' => 'outcomes.log']);
    // V1.2 E2: "Answered" on an open question (a They asked, a reply read as a question, an imported question).
    $r->post('/api/leads/{id}/questions/{qid}/answered', [PatientFileController::class, 'answered'], ['perm' => 'leads.write']);
    $r->post('/api/leads/{id}/tags', [PeopleController::class, 'addTag'], ['perm' => 'leads.write']);
    $r->delete('/api/leads/{id}/tags/{tag}', [PeopleController::class, 'removeTag'], ['perm' => 'leads.write']);
    $r->post('/api/leads/{id}/ask-hamza', [PeopleController::class, 'askHamza'], ['perm' => 'leads.write']);
    $r->post('/api/leads/{id}/inbound-call', [PeopleController::class, 'inboundCall'], ['perm' => 'outcomes.log']);
    $r->get('/api/board', [PeopleController::class, 'board'], ['perm' => 'leads.read', 'reads' => true]);
    $r->post('/api/practice/reset', [PeopleController::class, 'practiceReset'], ['perm' => 'practice.reset']);

    // messages, templates and script (CONTRACT §11). The server sends nothing itself: WhatsApp and email open on
    // the device, and a staff text waits in the outbox for Claude to send through Dentally, 08:00–21:00 (§9.22).
    $r->post('/api/leads/{id}/texts', [MessageController::class, 'text'], ['perm' => 'texts.send']);
    $r->post('/api/texts/{id}/cancel', [MessageController::class, 'cancelText'], ['perm' => 'texts.send']);
    $r->post('/api/leads/{id}/whatsapp', [MessageController::class, 'whatsapp'], ['perm' => 'leads.write']);
    $r->post('/api/leads/{id}/email', [MessageController::class, 'email'], ['perm' => 'leads.write']);
    $r->post('/api/messages/{id}/confirm', [MessageController::class, 'confirm'], ['perm' => 'leads.write']);
    $r->get('/api/templates', [MessageController::class, 'templates'], ['perm' => 'templates.read']);
    $r->get('/api/script', [MessageController::class, 'script'], ['perm' => 'templates.read']);

    // Ring next (CONTRACT §10)
    $r->get('/api/queue', [QueueController::class, 'queue'], ['perm' => 'queue.claim', 'background' => true]);
    $r->get('/api/queue/hidden', [QueueController::class, 'hidden'], ['perm' => 'queue.claim', 'reads' => true]); // a list with phones (B8)
    $r->post('/api/queue/claim', [QueueController::class, 'claim'], ['perm' => 'queue.claim']);
    $r->post('/api/locks/{id}/renew', [QueueController::class, 'renew'], ['perm' => 'queue.claim', 'background' => true]);
    $r->post('/api/locks/{id}/release', [QueueController::class, 'release'], ['perm' => 'queue.claim']);
    $r->post('/api/locks/{id}/break', [QueueController::class, 'break'], ['perm' => 'lock.break']);
    $r->post('/api/dials', [QueueController::class, 'dial'], ['perm' => 'outcomes.log']);
    $r->post('/api/dials/{id}/returned', [QueueController::class, 'returned'], ['perm' => 'outcomes.log']);
    $r->post('/api/dials/{id}/abandon', [QueueController::class, 'abandon'], ['perm' => 'outcomes.log']);
    $r->post('/api/leads/{id}/outcome', [QueueController::class, 'outcome'], ['perm' => 'outcomes.log']);
    $r->get('/api/finish-these', [QueueController::class, 'finishThese'], ['perm' => 'outcomes.log']);
    $r->post('/api/activity/{id}/undo', [QueueController::class, 'undo'], ['perm' => 'outcomes.log']);

    // ================================================================ the direct Meta link (CONTRACT §17)
    // The public webhook: literal paths only (any other path under /api/meta/webhook/ is a 404). Meta sends no
    // Origin and has no session: the X-Hub-Signature-256 HMAC is the control (MetaWebhookController / Meta\Webhook).
    $r->get('/api/meta/webhook', [MetaWebhookController::class, 'verify'], ['auth' => 'public']);
    $r->post('/api/meta/webhook', [MetaWebhookController::class, 'receive'], ['auth' => 'public', 'origin' => false]);
    // Settings › Meta connection (owner). Secrets are write-only; every change needs a re-auth.
    $r->get('/api/meta/status', [MetaAdminController::class, 'status'], ['perm' => 'meta.manage', 'background' => true]);
    $r->put('/api/meta/secrets/{key}', [MetaAdminController::class, 'putSecret'], ['perm' => 'meta.manage', 'reauth' => true]);
    $r->delete('/api/meta/secrets/{key}', [MetaAdminController::class, 'deleteSecret'], ['perm' => 'meta.manage', 'reauth' => true]);
    $r->post('/api/meta/verify-token', [MetaAdminController::class, 'verifyToken'], ['perm' => 'meta.manage', 'reauth' => true]);
    $r->post('/api/meta/discover', [MetaAdminController::class, 'discover'], ['perm' => 'meta.manage']);
    $r->put('/api/meta/assets', [MetaAdminController::class, 'putAssets'], ['perm' => 'meta.manage', 'reauth' => true]);
    $r->post('/api/meta/subscribe', [MetaAdminController::class, 'subscribe'], ['perm' => 'meta.manage', 'reauth' => true]);
    $r->post('/api/meta/check', [MetaAdminController::class, 'check'], ['perm' => 'meta.manage']);
    $r->patch('/api/meta/settings', [MetaAdminController::class, 'patchSettings'], ['perm' => 'meta.manage', 'reauth' => true]);
    $r->post('/api/meta/capi/test', [MetaAdminController::class, 'capiTest'], ['perm' => 'meta.manage']);

    // ================================================================ Claude sync, /api/v1 (CONTRACT §12)
    $r->get('/api/v1/ping', [SyncRunsController::class, 'ping'], ['auth' => 'token']);
    $r->post('/api/v1/runs', [SyncRunsController::class, 'start'], ['auth' => 'token', 'scope' => 'runs:write']);
    $r->post('/api/v1/runs/{id}/finish', [SyncRunsController::class, 'finish'], ['auth' => 'token', 'scope' => 'runs:write']);
    $r->post('/api/v1/leads:upsert', [SyncController::class, 'upsert'], ['auth' => 'token', 'scope' => 'leads:write']);
    $r->post('/api/v1/leads/upsert', [SyncController::class, 'upsert'], ['auth' => 'token', 'scope' => 'leads:write']);
    $r->get('/api/v1/leads/{id}', [SyncController::class, 'lead'], ['auth' => 'token', 'scope' => 'leads:read']);
    $r->get('/api/v1/changes', [SyncController::class, 'changes'], ['auth' => 'token', 'scope' => 'leads:read']);
    $r->post('/api/v1/outbox/claim', [SyncController::class, 'outboxClaim'], ['auth' => 'token', 'scope' => 'outbox:run']);
    $r->post('/api/v1/outbox/{id}/complete', [SyncController::class, 'outboxComplete'], ['auth' => 'token', 'scope' => 'outbox:run']);
    $r->post('/api/v1/outbox/{id}/fail', [SyncController::class, 'outboxFail'], ['auth' => 'token', 'scope' => 'outbox:run']);
    $r->post('/api/v1/persons/{id}/dentally', [SyncController::class, 'dentally'], ['auth' => 'token', 'scope' => 'dentally:write']);
    $r->post('/api/v1/leads/{id}/contact-events', [SyncController::class, 'contactEvents'], ['auth' => 'token', 'scope' => 'leads:write']);
    $r->post('/api/v1/leads/{id}/replies', [SyncController::class, 'replies'], ['auth' => 'token', 'scope' => 'replies:write']);
    $r->post('/api/v1/leads/{id}/stop', [SyncController::class, 'stop'], ['auth' => 'token', 'scope' => 'stop:write']);
    $r->post('/api/v1/ad-metrics', [SyncController::class, 'adMetrics'], ['auth' => 'token', 'scope' => 'metrics:write']);
    $r->post('/api/v1/import', [SyncController::class, 'import'], ['auth' => 'token', 'scope' => 'import:write']);
    $r->post('/api/v1/intake', [SyncController::class, 'intake'], ['auth' => 'token', 'scope' => 'intake:create']);
    // Claude's half of an erasure (week 3). The staff side is built (POST /api/leads/{id}/erase, B7); until this is,
    // nobody holds erase:run (ApiTokens::NOT_YET) and the erase answer lists the owner's own steps (still_to_do).
    $r->post('/api/v1/erasures/{id}/complete', $todo, ['auth' => 'token', 'scope' => 'erase:run', 'todo' => 'erase mirror (week 3)']);
};
