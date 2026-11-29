<?php

declare(strict_types=1);

namespace Noas\Middleware;

use InvalidArgumentException;
use Noas\Http\ProblemDetails;
use Noas\Http\Request;
use Noas\Http\Response;
use RuntimeException;

final readonly class RateLimitMiddleware implements MiddlewareInterface
{
    /** @var list<array{string, int}> */
    private array $trustedNetworks;

    /** @param array<mixed> $trustedProxies */
    public function __construct(
        private int $maxRequests = 60,
        private int $windowSeconds = 60,
        array $trustedProxies = [],
    ) {
        if (!array_is_list($trustedProxies)) {
            throw new InvalidArgumentException('Trusted proxies must be a list.');
        }
        $networks = [];
        foreach ($trustedProxies as $proxy) {
            if (!is_string($proxy)) {
                throw new InvalidArgumentException('Trusted proxies must be IP addresses or CIDR ranges.');
            }
            $parts = explode('/', $proxy);
            if (count($parts) > 2 || filter_var($parts[0], FILTER_VALIDATE_IP) === false) {
                throw new InvalidArgumentException('Invalid trusted proxy address or CIDR range.');
            }
            $packed = inet_pton($parts[0]);
            if ($packed === false) {
                throw new InvalidArgumentException('Invalid trusted proxy address.');
            }
            $maxPrefix = strlen($packed) * 8;
            if (isset($parts[1]) && (preg_match('/\A[0-9]+\z/', $parts[1]) !== 1 || (int) $parts[1] > $maxPrefix)) {
                throw new InvalidArgumentException('Invalid trusted proxy CIDR prefix.');
            }
            $networks[] = [$packed, isset($parts[1]) ? (int) $parts[1] : $maxPrefix];
        }
        $this->trustedNetworks = $networks;
    }
    public function handle(Request $request, callable $next): Response
    {
        $clientIp = $this->resolveClientIp($request);
        $routeKey = $request->method . ':' . $request->path;
        $bucketKey = 'noas_rl_' . hash('xxh128', $clientIp . '|' . $routeKey);
        [$count, $resetTimestamp] = function_exists('apcu_enabled') && apcu_enabled()
            ? $this->hitApcu($bucketKey)
            : $this->hitFile($bucketKey);
        $remaining = max(0, $this->maxRequests - $count);
        $retryAfter = max(1, $resetTimestamp - time());
        $headers = [
            'X-RateLimit-Limit' => (string) $this->maxRequests,
            'X-RateLimit-Remaining' => (string) $remaining,
            'X-RateLimit-Reset' => (string) $resetTimestamp,
        ];
        if ($count > $this->maxRequests) {
            return ProblemDetails::fromException(new RuntimeException('Too Many Requests. Please try again later.', 429))
                ->withHeaders([...$headers, 'Retry-After' => (string) $retryAfter]);
        }
        return $next($request)->withHeaders($headers);
    }
    /** @return array{int, int} */
    private function hitApcu(string $key): array
    {
        $metaKey = $key . '_reset';
        $now = time();
        if (!apcu_exists($key)) {
            $reset = $now + $this->windowSeconds;
            apcu_add($key, 0, $this->windowSeconds);
            apcu_add($metaKey, $reset, $this->windowSeconds);
        }
        $count = apcu_inc($key);
        $reset = apcu_fetch($metaKey);
        if (!is_int($count) || !is_int($reset)) {
            throw new RuntimeException('Unable to update APCu rate-limit bucket.');
        }
        return [$count, $reset];
    }
    /** @return array{int, int} */
    private function hitFile(string $key): array
    {
        $file = sys_get_temp_dir() . DIRECTORY_SEPARATOR . $key . '.json';
        $now = time();
        $fp = fopen($file, 'c+');
        if ($fp === false) {
            throw new RuntimeException('Unable to open rate-limit bucket.');
        }
        try {
            if (!flock($fp, LOCK_EX)) {
                throw new RuntimeException('Unable to lock rate-limit bucket.');
            }
            $raw = stream_get_contents($fp);
            if ($raw === false) {
                throw new RuntimeException('Unable to read rate-limit bucket.');
            }
            $data = $raw === '' ? ['count' => 0, 'reset' => $now + $this->windowSeconds] : json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
            if (!is_array($data) || !isset($data['count'], $data['reset']) || !is_int($data['count']) || !is_int($data['reset'])) {
                throw new RuntimeException('Invalid rate-limit bucket.');
            }
            $data = $data['reset'] <= $now
                ? ['count' => 1, 'reset' => $now + $this->windowSeconds]
                : ['count' => $data['count'] + 1, 'reset' => $data['reset']];
            $encoded = json_encode($data, JSON_THROW_ON_ERROR);
            if (!ftruncate($fp, 0) || !rewind($fp) || fwrite($fp, $encoded) !== strlen($encoded) || !fflush($fp)) {
                throw new RuntimeException('Unable to persist rate-limit bucket.');
            }
            return [$data['count'], $data['reset']];
        } finally {
            fclose($fp);
        }
    }
    private function resolveClientIp(Request $request): string
    {
        $remote = $request->attributes['remote_addr'] ?? '127.0.0.1';
        if (!is_string($remote) || filter_var($remote, FILTER_VALIDATE_IP) === false) {
            throw new RuntimeException('Request remote_addr attribute must be an IP address.');
        }
        $remote = $this->normalizeIp($remote);
        $forwarded = $request->header('x-forwarded-for');
        if (!$this->isTrusted($remote) || $forwarded === null || $forwarded === '') {
            return $remote;
        }
        $chain = [];
        foreach (explode(',', $forwarded) as $hop) {
            $hop = trim($hop);
            if (filter_var($hop, FILTER_VALIDATE_IP) === false) {
                return $remote;
            }
            $chain[] = $this->normalizeIp($hop);
        }
        foreach (array_reverse($chain) as $hop) {
            if (!$this->isTrusted($hop)) {
                return $hop;
            }
        }
        return $remote;
    }

    private function normalizeIp(string $address): string
    {
        $packed = inet_pton($address);
        $normalized = $packed === false ? false : inet_ntop($packed);
        if ($normalized === false) {
            throw new RuntimeException('Unable to normalize client IP address.');
        }
        return $normalized;
    }

    private function isTrusted(string $address): bool
    {
        $packed = inet_pton($address);
        if ($packed === false) {
            throw new RuntimeException('Unable to parse client IP address.');
        }
        foreach ($this->trustedNetworks as [$network, $prefix]) {
            if (strlen($packed) !== strlen($network)) {
                continue;
            }
            $bytes = intdiv($prefix, 8);
            $bits = $prefix % 8;
            if (substr($packed, 0, $bytes) !== substr($network, 0, $bytes)) {
                continue;
            }
            if ($bits === 0 || (ord($packed[$bytes]) & (0xff << (8 - $bits))) === (ord($network[$bytes]) & (0xff << (8 - $bits)))) {
                return true;
            }
        }
        return false;
    }
}
