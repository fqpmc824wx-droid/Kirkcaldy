<?php
declare(strict_types=1);

namespace KD\Core;

final class Json
{
    public static function encode(mixed $v): string
    {
        return json_encode($v, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION);
    }

    public static function decode(?string $s): mixed
    {
        if ($s === null || $s === '') {
            return null;
        }
        return json_decode($s, true, 64, JSON_THROW_ON_ERROR);
    }

    /**
     * Canonical JSON for hashing: object keys sorted recursively, no whitespace,
     * unescaped slashes and unicode. Lists keep their order. null -> "null".
     */
    public static function canonical(mixed $v): string
    {
        return self::encode(self::sortKeys($v));
    }

    private static function sortKeys(mixed $v): mixed
    {
        if (!is_array($v)) {
            return $v;
        }
        if (array_is_list($v)) {
            return array_map([self::class, 'sortKeys'], $v);
        }
        ksort($v, SORT_STRING);
        foreach ($v as $k => $x) {
            $v[$k] = self::sortKeys($x);
        }
        // An empty object must stay an object.
        return $v === [] ? new \stdClass() : $v;
    }
}
