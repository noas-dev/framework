<?php

declare(strict_types=1);

use Noas\Http\Response;

require_once __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/Fixtures/FrameworkFixtures.php';

function assertToolCalls(TestMcpCounterController $controller, int $expected): void
{
    assert($controller->calls === $expected);
}

/**
 * @param callable(string, string): void $check
 */
function withHttpServer(callable $check): void
{
    $socket = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
    if ($socket === false) {
        throw new RuntimeException($error ?? 'Cannot bind test server.', $errno ?? 0);
    }
    $address = stream_socket_get_name($socket, false);
    fclose($socket);
    if ($address === false) {
        throw new RuntimeException('Cannot determine test server address.');
    }
    $log = tempnam(sys_get_temp_dir(), 'noas-http-');
    if ($log === false) {
        throw new RuntimeException('Cannot create test server log.');
    }
    $process = proc_open([PHP_BINARY, '-d', 'zend.assertions=1', '-d', 'display_errors=0', '-S', $address, __DIR__ . '/http-server.php'], [
        0 => ['pipe', 'r'], 1 => ['file', $log, 'a'], 2 => ['file', $log, 'a'],
    ], $pipes);
    if (!is_resource($process)) {
        unlink($log);
        throw new RuntimeException('Cannot start test HTTP server.');
    }
    fclose($pipes[0]);
    try {
        $ready = false;
        for ($attempt = 0; $attempt < 100; $attempt++) {
            $connection = @stream_socket_client('tcp://' . $address, $errno, $error, 0.1);
            if ($connection !== false) {
                fclose($connection);
                $ready = true;
                break;
            }
            if (!proc_get_status($process)['running']) {
                break;
            }
            usleep(20_000);
        }
        if (!$ready) {
            throw new RuntimeException('Test server did not start: ' . file_get_contents($log));
        }
        $check('http://' . $address, $log);
    } finally {
        proc_terminate($process);
        proc_close($process);
        unlink($log);
    }
}

/**
 * @param list<string> $headers
 * @return array{int, list<string>, string}
 */
function httpRequest(string $url, string $method = 'GET', string $body = '', array $headers = []): array
{
    $context = stream_context_create(['http' => [
        'method' => $method, 'content' => $body, 'header' => $headers,
        'ignore_errors' => true, 'timeout' => 5,
    ]]);
    $result = file_get_contents($url, false, $context);
    $responseHeaders = http_get_last_response_headers();
    if ($result === false || $responseHeaders === null || !preg_match('/^HTTP\/\S+ (\d+)/', $responseHeaders[0], $match)) {
        throw new RuntimeException('HTTP fixture request failed: ' . $url);
    }
    return [(int) $match[1], $responseHeaders, $result];
}

/** @return array<string, mixed> */
function responseData(Response $response): array
{
    if (!is_string($response->body)) {
        throw new RuntimeException('Expected a JSON body, not a stream.');
    }
    return jsonData($response->body);
}

/** @return array<string, mixed> */
function jsonData(string $body): array
{
    $data = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
    if (!is_array($data)) {
        throw new RuntimeException('Expected a JSON object.');
    }
    $object = [];
    foreach ($data as $key => $value) {
        if (!is_string($key)) {
            throw new RuntimeException('Expected JSON object keys.');
        }
        $object[$key] = $value;
    }
    return $object;
}
