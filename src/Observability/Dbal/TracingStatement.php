<?php

declare(strict_types=1);

namespace App\Observability\Dbal;

use Doctrine\DBAL\Driver\Middleware\AbstractStatementMiddleware;
use Doctrine\DBAL\Driver\Result;
use Doctrine\DBAL\Driver\Statement;

final class TracingStatement extends AbstractStatementMiddleware
{
    public function __construct(Statement $statement, private readonly QueryTracer $tracer, private readonly string $sql)
    {
        parent::__construct($statement);
    }

    public function execute(): Result
    {
        return $this->tracer->trace($this->sql, fn (): Result => parent::execute());
    }
}
