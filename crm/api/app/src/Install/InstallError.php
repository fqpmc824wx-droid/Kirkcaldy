<?php
declare(strict_types=1);

namespace KD\Install;

/** A problem the person installing can fix; its message is shown on the page. */
final class InstallError extends \RuntimeException
{
}
