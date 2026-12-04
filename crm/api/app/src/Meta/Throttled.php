<?php
declare(strict_types=1);

namespace KD\Meta;

/** Meta asked us to slow down: skip polling for `minutes`. */
final class Throttled extends \RuntimeException
{
    public function __construct(public readonly int $minutes)
    {
        parent::__construct('throttled');
    }
}
