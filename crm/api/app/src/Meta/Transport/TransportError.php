<?php
declare(strict_types=1);

namespace KD\Meta\Transport;

/**
 * No answer from Graph. `kind` is a fixed code (connect, timeout, too_large, protocol, offline); the message
 * never holds a URL, a header or a body, so it is safe to log.
 */
final class TransportError extends \RuntimeException
{
    public function __construct(public readonly string $kind, public readonly bool $sent = false)
    {
        parent::__construct('graph transport: ' . $kind);
    }
}
