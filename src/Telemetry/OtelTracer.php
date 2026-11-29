<?php

declare(strict_types=1);

namespace Noas\Telemetry;

use RuntimeException;

final class OtelTracer
{
    private static ?string $traceId = null;
    private static ?string $spanId = null;
    /** @var list<array<string, mixed>> */
    private static array $childSpans = [];
    /**
     * @param array<string, string> $headers
     * @return array{traceId: string, spanId: string, parentSpanId: ?string, startTimeNano: int}
     */
    public static function startSpan(array $headers): array
    {
        $normalized = array_change_key_case($headers, CASE_LOWER);
        $incoming = $normalized['traceparent'] ?? null;
        $traceId = null;
        $parentSpanId = null;
        if (is_string($incoming) && preg_match('/^00-([a-f0-9]{32})-([a-f0-9]{16})-[a-f0-9]{2}$/', $incoming, $m)) {
            $traceId = $m[1];
            $parentSpanId = $m[2];
        }
        self::$traceId = $traceId ?? bin2hex(random_bytes(16));
        self::$spanId = bin2hex(random_bytes(8));
        self::$childSpans = [];
        return [
            'traceId' => self::$traceId,
            'spanId' => self::$spanId,
            'parentSpanId' => $parentSpanId,
            'startTimeNano' => (int) (microtime(true) * 1_000_000_000),
        ];
    }
    public static function getTraceparent(): ?string
    {
        if (self::$traceId === null || self::$spanId === null) {
            return null;
        }
        return "00-" . self::$traceId . "-" . self::$spanId . "-01";
    }
    /** @param array<string, string|int> $attributes */
    public static function recordChildSpan(string $name, int $startTimeNano, int $endTimeNano, array $attributes = [], bool $isError = false): void
    {
        if (self::$traceId === null || self::$spanId === null) {
            return;
        }
        $otelAttrs = [];
        foreach ($attributes as $k => $v) {
            $otelAttrs[] = is_int($v)
                ? ['key' => $k, 'value' => ['intValue' => $v]]
                : ['key' => $k, 'value' => ['stringValue' => (string) $v]];
        }
        self::$childSpans[] = [
            'traceId' => self::$traceId,
            'spanId' => bin2hex(random_bytes(8)),
            'parentSpanId' => self::$spanId,
            'name' => $name,
            'kind' => 3,
            'startTimeUnixNano' => (string) $startTimeNano,
            'endTimeUnixNano' => (string) $endTimeNano,
            'attributes' => $otelAttrs,
            'status' => ['code' => $isError ? 2 : 1],
        ];
    }
    /** @param array{traceId: string, spanId: string, parentSpanId: ?string, startTimeNano: int} $span */
    public static function endSpan(array $span, string $name, int $httpStatusCode): void
    {
        try {
            self::exportSpan($span, $name, $httpStatusCode);
        } finally {
            self::reset();
        }
    }
    /** @param array{traceId: string, spanId: string, parentSpanId: ?string, startTimeNano: int} $span */
    private static function exportSpan(array $span, string $name, int $httpStatusCode): void
    {
        $endpoint = getenv('OTEL_EXPORTER_OTLP_ENDPOINT') ?: '';
        if ($endpoint === '') {
            return;
        }
        $serviceName = getenv('OTEL_SERVICE_NAME') ?: 'noas-service';
        $endTimeNano = (int) (microtime(true) * 1_000_000_000);
        $rootSpan = [
            'traceId' => $span['traceId'],
            'spanId' => $span['spanId'],
            'name' => $name,
            'kind' => 2,
            'startTimeUnixNano' => (string) $span['startTimeNano'],
            'endTimeUnixNano' => (string) $endTimeNano,
            'attributes' => [
                ['key' => 'http.response.status_code', 'value' => ['intValue' => $httpStatusCode]],
            ],
            'status' => ['code' => $httpStatusCode >= 500 ? 2 : 1],
        ];
        if ($span['parentSpanId'] !== null) {
            $rootSpan['parentSpanId'] = $span['parentSpanId'];
        }
        $payload = json_encode([
            'resourceSpans' => [[
                'resource' => ['attributes' => [['key' => 'service.name', 'value' => ['stringValue' => $serviceName]]]],
                'scopeSpans' => [[
                    'scope' => ['name' => 'noas.telemetry', 'version' => '0.1.0'],
                    'spans' => [$rootSpan, ...self::$childSpans],
                ]],
            ]],
        ], JSON_THROW_ON_ERROR);
        $ch = curl_init(rtrim($endpoint, '/') . '/v1/traces');
        if ($ch === false) {
            throw new RuntimeException('Unable to initialize the OTLP exporter.');
        }
        try {
            if (!curl_setopt_array($ch, [
                CURLOPT_POST => true,
                CURLOPT_POSTFIELDS => $payload,
                CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT_MS => 50,
            ])) {
                throw new RuntimeException('Unable to configure the OTLP exporter.');
            }
            if (curl_exec($ch) === false) {
                throw new RuntimeException('OTLP export failed: ' . curl_error($ch));
            }
            $status = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            if ($status >= 400) {
                throw new RuntimeException("OTLP export failed with HTTP {$status}.");
            }
        } finally {
            curl_close($ch);
        }
    }
    public static function reset(): void
    {
        self::$traceId = null;
        self::$spanId = null;
        self::$childSpans = [];
    }
}
