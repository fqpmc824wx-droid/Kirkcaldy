<?php
declare(strict_types=1);

namespace KD\Meta;

/** A Meta call needs something the owner hasn't set up yet (a key, the app id, the Page). `what` is a fixed code. */
final class MetaNotReady extends \RuntimeException
{
    public function __construct(public readonly string $what)
    {
        parent::__construct('meta not set up: ' . $what);
    }
}
