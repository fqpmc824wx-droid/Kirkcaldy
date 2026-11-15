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
        return ($this->user['role'] ?? null) === 'owner';
    }

    public function userId(): int
    {
        if ($this->user === null) {
            throw new HttpError(401, 'unauthenticated');
        }
        return (int)$this->user['id'];
    }

    public function can(string $perm): bool
    {
        if ($this->user === null) {
            return false;
        }
        $this->perms ??= Permissions::forRole((string)$this->user['role']);
        return in_array($perm, $this->perms, true);
    }

    public function require(string $perm): void
    {
        if (!$this->can($perm)) {
            throw HttpError::forbidden();
        }
    }

    /** @return list<string> */
    public function permissions(): array
    {
        if ($this->user === null) {
            return [];
        }
        return $this->perms ??= Permissions::forRole((string)$this->user['role']);
    }

    public function hasScope(string $scope): bool
    {
        return $this->token !== null && ApiTokens::hasScope($this->token, $scope);
    }
}
