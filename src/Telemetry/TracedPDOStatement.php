<?php

declare(strict_types=1);

namespace Noas\Telemetry;

use PDOStatement;
use Throwable;

final class TracedPDOStatement extends PDOStatement
{
    private function __construct() {}
    /** @param array<int|string, mixed>|null $params */
    public function execute(?array $params = null): bool
    {
        $start = (int) (microtime(true) * 1_000_000_000);
        $isError = false;
        try {
            return parent::execute($params);
        } catch (Throwable $e) {
            $isError = true;
            throw $e;
        } finally {
            $end = (int) (microtime(true) * 1_000_000_000);
            $operation = strtok(trim($this->queryString), ' ') ?: 'QUERY';
            OtelTracer::recordChildSpan(
                name: 'SQL ' . strtoupper($operation),
                startTimeNano: $start,
                endTimeNano: $end,
                attributes: ['db.system' => 'sql', 'db.statement' => $this->queryString],
                isError: $isError
            );
        }
    }
}
