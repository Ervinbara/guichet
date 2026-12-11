<?php

declare(strict_types=1);

namespace App\Observability;

use OpenTelemetry\API\Trace\SpanKind;
use OpenTelemetry\API\Trace\StatusCode;
use OpenTelemetry\API\Trace\TracerInterface;
use OpenTelemetry\API\Trace\Propagation\TraceContextPropagator;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Middleware\MiddlewareInterface;
use Symfony\Component\Messenger\Middleware\StackInterface;
use Symfony\Component\Messenger\Stamp\ReceivedStamp;

/**
 * Relie le travail en arrière-plan à la requête qui l'a demandé.
 *
 * À l'envoi, le contexte de trace courant part avec le message ; dans le worker, le
 * traitement devient un span enfant. Le paiement et l'e-mail envoyé 200 ms plus tard
 * dans un autre processus apparaissent dans la même trace.
 */
final readonly class MessengerTracingMiddleware implements MiddlewareInterface
{
    public function __construct(private TracerInterface $tracer)
    {
    }

    public function handle(Envelope $envelope, StackInterface $stack): Envelope
    {
        $received = $envelope->last(ReceivedStamp::class);
        if (null === $received) {
            if (null === $envelope->last(TraceContextStamp::class)) {
                $carrier = [];
                TraceContextPropagator::getInstance()->inject($carrier);
                $headers = [];
                foreach ((array) $carrier as $name => $value) {
                    if (\is_string($name) && \is_string($value)) {
                        $headers[$name] = $value;
                    }
                }
                if ([] !== $headers) {
                    $envelope = $envelope->with(new TraceContextStamp($headers));
                }
            }

            return $stack->next()->handle($envelope, $stack);
        }

        $parent = TraceContextPropagator::getInstance()->extract($envelope->last(TraceContextStamp::class)->headers ?? []);
        $message = (new \ReflectionClass($envelope->getMessage()))->getShortName();
        $span = $this->tracer->spanBuilder('process '.$message)
            ->setSpanKind(SpanKind::KIND_CONSUMER)
            ->setParent($parent)
            ->setAttribute('messaging.system', 'symfony_messenger')
            ->setAttribute('messaging.operation.type', 'process')
            ->setAttribute('messaging.destination.name', $received->getTransportName())
            ->startSpan();
        $scope = $span->storeInContext($parent)->activate();

        try {
            return $stack->next()->handle($envelope, $stack);
        } catch (\Throwable $e) {
            $span->recordException($e);
            $span->setStatus(StatusCode::STATUS_ERROR, $e->getMessage());

            throw $e;
        } finally {
            $scope->detach();
            $span->end();
        }
    }
}
