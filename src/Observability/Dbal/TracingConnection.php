<?php

declare(strict_types=1);

namespace App\Observability\Dbal;

use Doctrine\DBAL\Driver\Connection;
use Doctrine\DBAL\Driver\Middleware\AbstractConnectionMiddleware;
use Doctrine\DBAL\Driver\Result;
use Doctrine\DBAL\Driver\Statement;

final class TracingConnection extends AbstractConnectionMiddleware
{
    public function __construct(Connection $connection, private readonly QueryTracer $tracer)
    {
        parent::__construct($connection);
    }

    public function prepare(string $sql): Statement
    {
        return new TracingStatement(parent::prepare($sql), $this->tracer, $sql);
    }

    public function query(string $sql): Result
    {
        return $this->tracer->trace($sql, fn (): Result => parent::query($sql));
    }

    public function exec(string $sql): int|string
    {
        return $this->tracer->trace($sql, fn (): int|string => parent::exec($sql));
    }

    public function beginTransaction(): void
    {
        $this->tracer->trace('BEGIN', fn () => parent::beginTransaction());
    }

    public function commit(): void
    {
        $this->tracer->trace('COMMIT', fn () => parent::commit());
    }

    public function rollBack(): void
    {
        $this->tracer->trace('ROLLBACK', fn () => parent::rollBack());
    }
}
