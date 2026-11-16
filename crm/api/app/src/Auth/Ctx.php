<?php
declare(strict_types=1);

namespace KD\Auth;

use KD\Core\Actor;
use KD\Core\Http\HttpError;

/**
 * The authenticated caller, passed to every handler as the second argument.
 *
 *   $ctx->user      array|null   the `user` row (staff), never for Claude
 *   $ctx->session   array|null   the `session` row
 *   $ctx->token     array|null   the `api_token` row (Claude / intake)
 *   $ctx->actor     Actor        for Audit/ChangeFeed (already set globally)
 */
final class Ctx
{
    /** @var list<string>|null */
    private ?array $perms = null;

    public function __construct(
        public readonly Actor $actor,
        public readonly ?array $user = null,
        public readonly ?array $session = null,
        public readonly ?array $token = null,
    ) {
    }

    public static function anonymous(Actor $actor): self
    {
        return new self($actor);
    }

    public function isStaff(): bool
    {
        return $this->user !== null;
    }

    public function isClaude(): bool
    {
        return $this->token !== null;
    }

    public function isOwner(): bool
    {
        // A device (link) session is never treated as the owner, whatever the role row says (Permissions::NEVER_ON_LINK).
        return ($this->user['role'] ?? null) === 'owner' && !$this->isDeviceSession();
    }

    public function userId(): int
    {
        if ($this->user === null) {
            throw new HttpError(401, 'unauthenticated');
        }
        return (int)$this->user['id'];
    }

    /** A no-password device session (made by a one-tap link, CONTRACT §2.2). */
    public function isDeviceSession(): bool
    {
        return ($this->session['kind'] ?? '') === 'device';
    }

    public function can(string $perm): bool
    {
        return in_array($perm, $this->permissions(), true);
    }

    public function require(string $perm): void
    {
        if (!$this->can($perm)) {
            // The role has it, but a device session never exercises owner-level rights (Permissions::NEVER_ON_LINK).
            if ($this->user !== null && $this->isDeviceSession() && in_array($perm, Permissions::forRole((string)$this->user['role']), true)) {
                throw new HttpError(403, 'ask_owner', 'Only Hamza can do this. Ask Hamza.');
            }
            throw HttpError::forbidden();
        }
    }

    /** @return list<string> the role's permissions; on a device session without NEVER_ON_LINK */
    public function permissions(): array
    {
        if ($this->user === null) {
            return [];
        }
        return $this->perms ??= self::effective((string)$this->user['role'], $this->session);
    }

    /** @return list<string> */
    public static function effective(string $role, ?array $session): array
    {
        $perms = Permissions::forRole($role);
        if (($session['kind'] ?? '') === 'device') {
            $perms = array_values(array_diff($perms, Permissions::NEVER_ON_LINK));
        }
        return $perms;
    }

    public function hasScope(string $scope): bool
    {
        return $this->token !== null && ApiTokens::hasScope($this->token, $scope);
    }
}
