<?php

declare(strict_types=1);

namespace App\Observability;

use Symfony\Component\Messenger\Stamp\StampInterface;

/** En-têtes W3C (traceparent) voyageant avec le message jusqu'au worker. */
final readonly class TraceContextStamp implements StampInterface
{
    /** @param array<string, string> $headers */
    public function __construct(public array $headers)
    {
    }
}
