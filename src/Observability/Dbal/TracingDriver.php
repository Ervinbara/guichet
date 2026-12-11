<?php

declare(strict_types=1);

namespace App\Observability\Dbal;

use Doctrine\DBAL\Driver;
use Doctrine\DBAL\Driver\Middleware\AbstractDriverMiddleware;

final class TracingDriver extends AbstractDriverMiddleware
{
    public function __construct(Driver $driver, private readonly QueryTracer $tracer)
    {
        parent::__construct($driver);
    }

    public function connect(#[\SensitiveParameter] array $params): Driver\Connection
    {
        $driver = \is_string($params['driver'] ?? null) ? $params['driver'] : '';
        $system = match (true) {
            str_contains($driver, 'pgsql') => 'postgresql',
            str_contains($driver, 'sqlite') => 'sqlite',
            str_contains($driver, 'mysql') => 'mysql',
            default => 'other_sql',
        };

        return new TracingConnection(parent::connect($params), $this->tracer->withSystem($system));
    }
}
