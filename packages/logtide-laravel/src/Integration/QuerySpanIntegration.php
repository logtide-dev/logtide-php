<?php

declare(strict_types=1);

namespace LogTide\Laravel\Integration;

use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use LogTide\State\HubInterface;
use LogTide\Tracing\DatabaseSpan;

/**
 * Records every query as a CLIENT span of the active span. The duration comes from the query
 * event, so the span is created after the fact; bindings are never recorded.
 */
class QuerySpanIntegration
{
    public function __construct(
        private readonly HubInterface $hub,
    ) {
    }

    public function register(): void
    {
        DB::listen(function (QueryExecuted $query): void {
            try {
                $end = microtime(true);
                $driver = $query->connection->getDriverName();

                DatabaseSpan::record(
                    $this->hub,
                    DatabaseSpan::systemFromDriver($driver),
                    $query->sql,
                    $end - ($query->time / 1000),
                    $end,
                    $query->connection->getDatabaseName(),
                );
            } catch (\Throwable) {
                // tracing must never break a query
            }
        });
    }
}
