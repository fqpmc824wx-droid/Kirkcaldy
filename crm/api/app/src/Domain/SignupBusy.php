<?php
declare(strict_types=1);

namespace KD\Domain;

/** The sign-up lock is held by another path (Signups::withLock): try again shortly. */
final class SignupBusy extends \RuntimeException
{
    public function __construct()
    {
        parent::__construct('sign-up lock busy');
    }
}
