<?php
declare(strict_types=1);

namespace KD\Core;

/**
 * Who is acting right now. Set once per request by the Kernel (after auth),
 * or by CLI entry points (system). Audit::record() and ChangeFeed read it.
 *
 * updated_by / created_by / *_by VARCHAR(32) columns store Actor::tag():
 *   a user's numeric id as a string ("12"), "claude", "system", "patient", "installer".
 */
final class Actor
{
    private static ?self $current = null;

    public function __construct(
        public readonly string $type,          // user | claude | system | patient | installer
        public readonly ?int $userId = null,   // user.id when type = user
        public readonly ?int $tokenId = null,  // api_token.id when type = claude
        public readonly ?int $sessionId = null,
        public readonly ?string $ip = null,
        public readonly ?string $userAgent = null,
    ) {
    }

    public static function set(?self $a): void
    {
        self::$current = $a;
    }

    public static function current(): self
    {
        return self::$current ??= new self('system');
    }

    public static function system(): self
    {
        return new self('system');
    }

    /** Value for *_by columns. */
    public function tag(): string
    {
        return match ($this->type) {
            'user' => (string)$this->userId,
            default => $this->type,
        };
    }

    /** Value for audit.actor_id. */
    public function auditId(): ?string
    {
        return match ($this->type) {
            'user' => $this->userId === null ? null : (string)$this->userId,
            'claude' => $this->tokenId === null ? null : 'token:' . $this->tokenId,
            default => null,
        };
    }
}
