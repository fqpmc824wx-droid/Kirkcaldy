<?php
declare(strict_types=1);

namespace KD\Meta\Transport;

/**
 * One HTTP exchange with Graph (or with the fake Graph server in tests). Only KD\Meta\Graph builds the
 * request; a transport just carries it. A transport never follows redirects and never retries.
 */
interface Transport
{
    /**
     * @param array<string,string> $headers
     * @return array{status:int, headers:array<string,string>, body:string} headers lower-cased
     * @throws TransportError when the request never got an answer (DNS, connect, timeout, too big)
     */
    public function send(string $method, string $url, array $headers, ?string $body, int $timeoutSeconds): array;
}
