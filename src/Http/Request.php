<?php

declare(strict_types=1);

namespace Noas\Http;

use InvalidArgumentException;
use RuntimeException;

final readonly class Request
{
    /** @var array<string, string> */
    public array $headers;
    /**
     * @param array<string, string> $headers En-têtes normalisés en minuscules
     * @param array<string, mixed> $query
     * @param array<string, mixed> $attributes Données attachées par les middlewares (ex: AuthUser)
     */
    public function __construct(
        public string $method,
        public string $path,
        array $headers = [],
        public array $query = [],
        public string $rawBody = '',
        public array $attributes = [],
    ) {
        $this->headers = array_change_key_case($headers, CASE_LOWER);
    }

    public static function fromGlobals(int $maxBodyBytes = 1_048_576): self
    {
        if ($maxBodyBytes < 1) {
            throw new InvalidArgumentException('Request body limit must be positive.');
        }
        $headers = [];
        foreach ($_SERVER as $key => $value) {
            if (!is_string($value)) {
                continue;
            }
            if (str_starts_with($key, 'HTTP_')) {
                $name = strtolower(str_replace('_', '-', substr($key, 5)));
                $headers[$name] = $value;
            } elseif (in_array($key, ['CONTENT_TYPE', 'CONTENT_LENGTH'], true)) {
                $name = strtolower(str_replace('_', '-', $key));
                $headers[$name] = $value;
            }
        }

        $uri = is_string($_SERVER['REQUEST_URI'] ?? null) ? $_SERVER['REQUEST_URI'] : '/';
        $path = parse_url($uri, PHP_URL_PATH) ?: '/';
        $method = is_string($_SERVER['REQUEST_METHOD'] ?? null) ? strtoupper($_SERVER['REQUEST_METHOD']) : 'GET';
        $input = fopen('php://input', 'rb');
        if ($input === false) {
            throw new RuntimeException('Unable to read the request body.');
        }
        try {
            $rawBody = '';
            while (!feof($input)) {
                $remaining = $maxBodyBytes - strlen($rawBody);
                $chunk = fread($input, min(8192, max(1, $remaining)));
                if ($chunk === false || ($chunk === '' && !feof($input))) {
                    throw new RuntimeException('Unable to read the request body.');
                }
                if ($remaining === 0 && $chunk !== '') {
                    throw new RuntimeException('Request payload exceeds maximum allowed size.', 413);
                }
                $rawBody .= $chunk;
            }
        } finally {
            fclose($input);
        }

        /** @var array<string, mixed> $query */
        $query = $_GET;

        return new self(
            method: $method,
            path: $path,
            headers: $headers,
            query: $query,
            rawBody: $rawBody,
            attributes: ['remote_addr' => is_string($_SERVER['REMOTE_ADDR'] ?? null) ? $_SERVER['REMOTE_ADDR'] : '127.0.0.1'],
        );
    }

    public function header(string $name): ?string
    {
        return $this->headers[strtolower($name)] ?? null;
    }

    public function withAttribute(string $name, mixed $value): self
    {
        $attributes = $this->attributes;
        $attributes[$name] = $value;

        return new self($this->method, $this->path, $this->headers, $this->query, $this->rawBody, $attributes);
    }
}
