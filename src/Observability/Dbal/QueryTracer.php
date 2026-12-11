<?php

declare(strict_types=1);

namespace App\Observability\Dbal;

use OpenTelemetry\API\Trace\Span;
use OpenTelemetry\API\Trace\SpanKind;
use OpenTelemetry\API\Trace\StatusCode;
use OpenTelemetry\API\Trace\TracerInterface;

final readonly class QueryTracer
{
    public function __construct(private TracerInterface $tracer, private string $system = 'postgresql')
    {
    }

    public function withSystem(string $system): self
    {
        return new self($this->tracer, $system);
    }

    /**
     * @template T
     *
     * @param \Closure(): T $query
     *
     * @return T
     */
    public function trace(string $sql, \Closure $query): mixed
    {
        // Hors requête ou message tracé (worker qui interroge sa file chaque seconde,
        // tâches planifiées) : pas de trace isolée, ce serait du bruit.
        if (!Span::getCurrent()->isRecording()) {
            return $query();
        }

        $span = $this->tracer->spanBuilder(self::summary($sql))
            ->setSpanKind(SpanKind::KIND_CLIENT)
            ->setAttribute('db.system.name', $this->system)
            // Requêtes paramétrées : le texte ne contient aucune donnée client.
            ->setAttribute('db.query.text', mb_substr($sql, 0, 2000))
            ->startSpan();
        try {
            return $query();
        } catch (\Throwable $e) {
            $span->recordException($e);
            $span->setStatus(StatusCode::STATUS_ERROR);

            throw $e;
        } finally {
            $span->end();
        }
    }

    /**
     * « SELECT ticket_category », « UPDATE customer_order » : lisible et regroupable.
     *
     * @return non-empty-string
     */
    public static function summary(string $sql): string
    {
        $sql = ltrim($sql);
        $operation = strtoupper(strtok($sql, " \n\t(") ?: '');
        if ('' === $operation) {
            return 'SQL';
        }
        if (1 === preg_match('/\b(?:FROM|INTO|UPDATE|JOIN)\s+"?([a-z_][a-z0-9_]*)/i', $sql, $match)) {
            return $operation.' '.$match[1];
        }

        return $operation;
    }
}
