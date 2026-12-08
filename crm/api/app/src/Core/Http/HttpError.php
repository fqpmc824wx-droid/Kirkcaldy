<?php
declare(strict_types=1);

namespace KD\Core\Http;

/**
 * Throw anywhere in a handler to return an application/problem+json error.
 *
 *   throw new HttpError(422, 'outside_window', 'Calls open at 08:00');
 *   throw HttpError::validation(['dob' => 'Date of birth as day, month, year']);
 *   throw HttpError::conflict($currentRecord);
 *
 * `detail` is plain-English, user-facing copy where the UI can show it as is.
 */
final class HttpError extends \RuntimeException
{
    /** @param array<string,mixed> $extra merged into the problem body */
    public function __construct(
        public readonly int $status,
        public readonly string $errorCode,
        public readonly string $detail = '',
        public readonly array $extra = [],
        public readonly array $headers = [],
    ) {
        parent::__construct($errorCode . ($detail !== '' ? ': ' . $detail : ''), $status);
    }

    /** @param array<string,string> $fields field => message */
    public static function validation(array $fields, string $detail = 'Some details need fixing.'): self
    {
        return new self(400, 'validation_failed', $detail, ['fields' => $fields]);
    }

    /** 409 optimistic-concurrency conflict, with the current record so the UI can reload it. */
    public static function conflict(mixed $current, string $detail = 'Someone else just updated this.'): self
    {
        return new self(409, 'version_conflict', $detail, ['current' => $current]);
    }

    /** 422 house-rule refusal: stop_on, outside_window, text_already_used, landline, paused, cooloff, ... */
    public static function rule(string $code, string $detail, array $extra = []): self
    {
        return new self(422, $code, $detail, $extra);
    }

    public static function notFound(string $detail = 'Not found.'): self
    {
        return new self(404, 'not_found', $detail);
    }

    public static function forbidden(string $detail = 'You can\'t do that.'): self
    {
        return new self(403, 'forbidden', $detail);
    }
}
