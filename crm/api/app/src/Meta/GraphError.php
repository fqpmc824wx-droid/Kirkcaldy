<?php
declare(strict_types=1);

namespace KD\Meta;

/**
 * Meta answered with an error. Built only from error.code, error_subcode and fbtrace_id (Appendix D):
 * Meta's own message and the request URL never go into it, a log or a flag.
 */
final class GraphError extends \RuntimeException
{
    public function __construct(
        public readonly int $graphCode,
        public readonly ?int $subcode,
        public readonly int $httpStatus,
        public readonly ?string $fbtrace = null,
        /** Meta's own words (error_user_title / error_user_msg / message). Shown only to the owner on the
         *  "Send test event" answer, which carries nobody's data; never logged, stored or put in a flag. */
        public readonly ?string $userText = null,
    ) {
        parent::__construct('graph:' . $graphCode . ($subcode !== null ? '/' . $subcode : ''));
    }

    /** "graph:190" or "graph:100/33": the form stored in error_code / last_error columns. */
    public function code(): string
    {
        return $this->getMessage();
    }

    public function is(int $code, ?int $subcode = null): bool
    {
        return $this->graphCode === $code && ($subcode === null || $this->subcode === $subcode);
    }

    /** Token invalid or expired (190), or a permission is missing (10, 200–299). */
    public function isAuth(): bool
    {
        return $this->graphCode === 190 || $this->graphCode === 10 || ($this->graphCode >= 200 && $this->graphCode < 300) || $this->graphCode === 104;
    }

    /** Rate limits (Appendix D): back off, never hammer. */
    public function isThrottle(): bool
    {
        return in_array($this->graphCode, [4, 17, 32, 613, 80001, 80005], true);
    }
}
