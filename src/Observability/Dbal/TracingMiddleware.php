<?php

declare(strict_types=1);

namespace App\Observability\Dbal;

use App\Observability\TracerProviderFactory;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsMiddleware;
use Doctrine\DBAL\Driver;
use Doctrine\DBAL\Driver\Middleware;
use OpenTelemetry\API\Trace\TracerInterface;

/** Un span par requête SQL, sous la requête HTTP ou le message qui l'a provoquée. */
#[AsMiddleware]
final readonly class TracingMiddleware implements Middleware
{
    public function __construct(
        private TracerInterface $tracer,
        private TracerProviderFactory $config,
    ) {
    }

    public function wrap(Driver $driver): Driver
    {
        // Traçage désactivé : aucune enveloppe, aucun coût.
        return $this->config->isEnabled() ? new TracingDriver($driver, new QueryTracer($this->tracer)) : $driver;
    }
}
