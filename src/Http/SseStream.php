<?php
declare(strict_types=1);

namespace Noas\Http;

use Closure;
use Generator;

final readonly class SseStream
{
    /**
     * @param Closure(): Generator<string, mixed> $producer
     */
    public function __construct(
        public Closure $producer
    ) {}

    public function send(): void
    {
        while (ob_get_level() > 0) {
            ob_end_flush();
        }

        foreach (($this->producer)() as $event => $data) {
            if (connection_aborted()) {
                break;
            }
            $payload = is_string($data) ? $data : json_encode($data, JSON_THROW_ON_ERROR);
            if ($event !== '') {
                echo "event: {$event}\n";
            }
            echo "data: {$payload}\n\n";
            flush();
        }
    }
}
