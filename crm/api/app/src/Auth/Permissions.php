<?php
declare(strict_types=1);

namespace KD\Auth;

use KD\Core\Db;

/** role_permission is data (D28). The API re-checks every permission on the server (§10.1). */
final class Permissions
{
    /**
     * Never on a no-password device (link) session (CONTRACT §2.2, M30): the owner-only set from 0002 plus
     * texts.override (0007) and meta.manage (0008). Link sign-in is allowed only for a role that holds none of these,
     * checked by permission, not by the role's name, because roles are data (D28); and Ctx drops them from a
     * device session whatever its role says.
     */
    public const NEVER_ON_LINK = [
        'stop.undo', 'lock.break', 'flags.resolve_any', 'merge', 'bulk', 'lists.save', 'templates.edit',
        'blocked_terms.manage', 'rules.manage', 'claude.pause', 'practice_mode.switch', 'money.view', 'team.view_all',
        'audit.view', 'export', 'erase', 'users.manage', 'shifts.manage', 'settings.manage', 'api_tokens.manage',
        'practice.reset', 'text.log_external', 'texts.override', 'meta.manage',
    ];

    /** May someone with this role sign in with a one-tap link? True when the role holds no NEVER_ON_LINK permission. */
    public static function linkAllowed(string $role): bool
    {
        return array_intersect(self::forRole($role), self::NEVER_ON_LINK) === [];
    }

    /** @var array<string,list<string>> */
    private static array $cache = [];

    /** @return list<string> */
    public static function forRole(string $role): array
    {
        return self::$cache[$role] ??= array_values(array_map(
            'strval',
            array_column(Db::all('SELECT permission FROM role_permission WHERE role_key = :r ORDER BY permission', ['r' => $role]), 'permission')
        ));
    }

    public static function reset(): void
    {
        self::$cache = [];
    }
}
