<?php
declare(strict_types=1);

namespace KD\Core;

/**
 * A personal value on its way into a bound *_enc column (Crypto::BOUND). Writers put Crypto::field($plain) in the row
 * they build; Db::insert/Db::update (and Leads::update) seal it for exactly that table, column and row
 * (Crypto::sealField), because only they know which row it lands in. Deliberately not stringable: bound into any
 * other SQL by mistake, it fails loudly instead of storing something unbound.
 */
final class FieldSeal
{
    public function __construct(public readonly string $plain)
    {
    }

    public function __debugInfo(): array
    {
        return ['plain' => '(hidden)'];
    }
}
