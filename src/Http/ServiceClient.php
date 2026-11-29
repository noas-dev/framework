<?php
declare(strict_types=1);

namespace Noas\Http;

use Noas\Telemetry\OtelTracer;
use RuntimeException;

final readonly class ServiceClient
{
    public function __construct(
        private string $baseUrl,
        private float $timeoutSeconds = 5.0,
    ) {}

    /**
     * @template T of object
     * @param class-string<T> $responseDtoClass
     * @return T
     */
    public function request(string $method, string $path, string $responseDtoClass, ?object $bodyDto = null): object
    {
        if ($method === '') {
            throw new RuntimeException('HTTP method must not be empty.');
        }
        $url = rtrim($this->baseUrl, '/') . '/' . ltrim($path, '/');
        $ch = curl_init($url);
        if ($ch === false) {
            throw new RuntimeException("Unable to initialize cURL for {$url}");
        }

        $headers = ['Accept: application/json'];
        if ($tp = OtelTracer::getTraceparent()) {
            $headers[] = "traceparent: {$tp}";
        }

        $options = [
            CURLOPT_CUSTOMREQUEST => strtoupper($method),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT_MS => (int) ($this->timeoutSeconds * 1000),
            CURLOPT_HTTPHEADER => $headers,
        ];

        if ($bodyDto !== null) {
            $headers[] = 'Content-Type: application/json';
            $options[CURLOPT_HTTPHEADER] = $headers;
            $options[CURLOPT_POSTFIELDS] = json_encode($bodyDto, JSON_THROW_ON_ERROR);
        }

        $start = (int) (microtime(true) * 1_000_000_000);
        curl_setopt_array($ch, $options);
        $rawResponse = curl_exec($ch);
        $statusCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $error = curl_error($ch);
        curl_close($ch);
        $end = (int) (microtime(true) * 1_000_000_000);

        $isError = ($rawResponse === false || $statusCode >= 400);
        OtelTracer::recordChildSpan(
            name: strtoupper($method) . ' ' . $url,
            startTimeNano: $start,
            endTimeNano: $end,
            attributes: ['http.status_code' => $statusCode],
            isError: $isError
        );

        if ($isError) {
            throw new RuntimeException("Upstream service error ({$statusCode}) on {$url}: {$error}", $statusCode ?: 502);
        }

        /** @var array<string, mixed> $data */
        $data = json_decode((string) $rawResponse, true, 512, JSON_THROW_ON_ERROR);
        return new $responseDtoClass(...$data);
    }
}
