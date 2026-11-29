<?php

declare(strict_types=1);

namespace Noas\Http;

use RuntimeException;

final readonly class Response
{
    /** @var array<string, string> */
    public array $headers;

    /**
     * @param array<string, string> $headers
     */
    public function __construct(
        public string|SseStream $body = '',
        public int $status = 200,
        array $headers = [],
    ) {
        $defaults = $body instanceof SseStream
            ? ['content-type' => 'text/event-stream; charset=utf-8', 'cache-control' => 'no-cache', 'connection' => 'keep-alive', 'x-accel-buffering' => 'no']
            : ['content-type' => 'application/json; charset=utf-8'];
        $this->headers = array_replace($defaults, array_change_key_case($headers, CASE_LOWER));
    }

    /** @param array<string, string> $headers */
    public static function json(mixed $data, int $status = 200, array $headers = []): self
    {
        $encoded = json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        return new self(
            body: $encoded,
            status: $status,
            headers: $headers,
        );
    }

    /**
     * @param array<string, string> $headers
     */
    public function withHeaders(array $headers): self
    {
        return new self($this->body, $this->status, array_replace($this->headers, array_change_key_case($headers, CASE_LOWER)));
    }

    public function send(): void
    {
        if (headers_sent()) {
            throw new RuntimeException('Cannot send a response after headers have been sent.');
        }
        http_response_code($this->status);
        foreach ($this->headers as $name => $value) {
            header("{$name}: {$value}");
        }
        if ($this->status === 204) {
            return;
        }
        if ($this->body instanceof SseStream) {
            $this->body->send();
        } else {
            echo $this->body;
        }
    }
}
