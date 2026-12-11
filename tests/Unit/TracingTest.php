<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Observability\Dbal\QueryTracer;
use App\Observability\MessengerTracingMiddleware;
use App\Observability\TraceContextStamp;
use OpenTelemetry\API\Trace\SpanKind;
use OpenTelemetry\SDK\Trace\SpanDataInterface;
use OpenTelemetry\SDK\Trace\SpanExporter\InMemoryExporter;
use OpenTelemetry\SDK\Trace\SpanProcessor\SimpleSpanProcessor;
use OpenTelemetry\SDK\Trace\TracerProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Middleware\StackMiddleware;
use Symfony\Component\Messenger\Stamp\ReceivedStamp;

final class TracingTest extends TestCase
{
    public function testTheWorkerContinuesTheTraceOfTheRequestThatQueuedTheMessage(): void
    {
        $exporter = new InMemoryExporter();
        $tracer = (new TracerProvider(new SimpleSpanProcessor($exporter)))->getTracer('test');
        $middleware = new MessengerTracingMiddleware($tracer);

        // Requête HTTP en cours : le message envoyé emporte son contexte.
        $request = $tracer->spanBuilder('POST payment')->startSpan();
        $scope = $request->activate();
        $sent = $middleware->handle(new Envelope(new \stdClass()), new StackMiddleware());
        $scope->detach();
        $request->end();
        self::assertNotNull($sent->last(TraceContextStamp::class));

        // Plus tard, dans le worker.
        $middleware->handle($sent->with(new ReceivedStamp('async')), new StackMiddleware());

        $spans = $exporter->getSpans();
        self::assertCount(2, $spans);
        [$http, $consumer] = $spans;
        self::assertInstanceOf(SpanDataInterface::class, $http);
        self::assertInstanceOf(SpanDataInterface::class, $consumer);
        self::assertSame('process stdClass', $consumer->getName());
        self::assertSame(SpanKind::KIND_CONSUMER, $consumer->getKind());
        self::assertSame($http->getTraceId(), $consumer->getTraceId(), 'même trace');
        self::assertSame($http->getSpanId(), $consumer->getParentSpanId(), 'le traitement est l\'enfant de la requête');
    }

    public function testSqlSpansAreNamedAfterTheOperationAndTable(): void
    {
        self::assertSame('SELECT ticket_category', QueryTracer::summary('SELECT c.id FROM ticket_category c WHERE c.event_id = ?'));
        self::assertSame('UPDATE ticket', QueryTracer::summary("UPDATE ticket SET scanned_at = ? WHERE code = ?"));
        self::assertSame('INSERT customer_order', QueryTracer::summary('INSERT INTO customer_order (id) VALUES (?)'));
        self::assertSame('COMMIT', QueryTracer::summary('COMMIT'));
    }
}
