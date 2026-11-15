<?php
declare(strict_types=1);

namespace KD\Auth;

use KD\Core\Db;

/** role_permission is data (D28). The API re-checks every permission on the server (§10.1). */
final class Permissions
{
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
