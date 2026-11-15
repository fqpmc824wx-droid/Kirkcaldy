<?php
declare(strict_types=1);

namespace KD\Meta\Transport;

/**
 * The in-process fake (META_INTEGRATION §8.2): it never touches the network. Tests hand it the fake Graph
 * server's route table (api/tests/fake_graph/FakeGraph.php) as $handler; without one, every call fails as
 * "offline", which is what dev and test instances get when no loopback fake server is configured.
 */
final class FakeTransport implements Transport
{
    /** @param (callable(string,string,array<string,string>,?string):array{status:int,headers:array<string,string>,body:string})|null $handler */
    public function __construct(private $handler = null)
    {
    }

    public function send(string $method, string $url, array $headers, ?string $body, int $timeoutSeconds): array
    {
        if ($this->handler === null) {
            throw new TransportError('offline');
        }
        $lower = [];
        foreach ($headers as $k => $v) {
            $lower[strtolower($k)] = $v;
        }
        return ($this->handler)($method, $url, $lower, $body);
    }
}
