<?php

declare(strict_types=1);

namespace App\Observability;

use OpenTelemetry\API\Trace\TracerProviderInterface;
use OpenTelemetry\SDK\Trace\TracerProviderInterface as SdkTracerProvider;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\Event\TerminateEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Messenger\Event\WorkerMessageFailedEvent;
use Symfony\Component\Messenger\Event\WorkerMessageHandledEvent;

/**
 * Les processus vivent longtemps (FrankenPHP en mode worker, workers Messenger) :
 * on vide le lot de spans après chaque requête ou message, une fois la réponse envoyée.
 */
final readonly class TraceFlushSubscriber
{
    public function __construct(private TracerProviderInterface $provider)
    {
    }

    #[AsEventListener(KernelEvents::TERMINATE, priority: -4096)]
    #[AsEventListener(WorkerMessageHandledEvent::class)]
    #[AsEventListener(WorkerMessageFailedEvent::class)]
    public function flush(TerminateEvent|WorkerMessageHandledEvent|WorkerMessageFailedEvent $event): void
    {
        if ($this->provider instanceof SdkTracerProvider) {
            $this->provider->forceFlush();
        }
    }
}
