<?php
declare(strict_types=1);

/**
 * The fake Graph server over HTTP (TEST ONLY; META_INTEGRATION §8.2):
 *   KD_FAKE_GRAPH_DIR=<dir> php -S 127.0.0.1:8090 api/tests/fake_graph/router.php
 * and meta.graph_base = http://127.0.0.1:8090 in the instance's secret.php (env test).
 */

require __DIR__ . '/FakeGraph.php';

$headers = [];
foreach ($_SERVER as $k => $v) {
    if (str_starts_with($k, 'HTTP_')) {
        $headers[strtolower(str_replace('_', '-', substr($k, 5)))] = (string)$v;
    }
}
if (isset($_SERVER['CONTENT_TYPE'])) {
    $headers['content-type'] = (string)$_SERVER['CONTENT_TYPE'];
}
$method = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET'));
$body = $method === 'GET' ? null : (string)file_get_contents('php://input');
$url = 'http://127.0.0.1' . (string)($_SERVER['REQUEST_URI'] ?? '/');
$r = KDTest\FakeGraph::handle($method, $url, $headers, $body);
http_response_code($r['status']);
foreach ($r['headers'] as $k => $v) {
    header("$k: $v");
}
echo $r['body'];
return true;
