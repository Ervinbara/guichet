<?php

declare(strict_types=1);

namespace App\Observability;

use OpenTelemetry\API\Trace\Propagation\TraceContextPropagator;
use OpenTelemetry\API\Trace\SpanInterface;
use OpenTelemetry\API\Trace\SpanKind;
use OpenTelemetry\API\Trace\StatusCode;
use OpenTelemetry\API\Trace\TracerInterface;
use OpenTelemetry\Context\ScopeInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\Event\TerminateEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Un span par requête HTTP, parent de tout ce qu'elle déclenche (SQL, messages).
 *
 * Reprend un en-tête `traceparent` entrant : une trace commencée par un répartiteur
 * de charge ou une appli mobile continue ici.
 */
final class HttpTracingSubscriber implements EventSubscriberInterface
{
    /** Sondes appelées toutes les quelques secondes : les tracer noierait les vraies requêtes. */
    private const array IGNORED_PATHS = ['/sante'];

    private ?SpanInterface $span = null;
    private ?ScopeInterface $scope = null;

    public function __construct(
        private readonly TracerInterface $tracer,
        private readonly TracerProviderFactory $config,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [
            KernelEvents::REQUEST => ['onRequest', 4096],
            KernelEvents::EXCEPTION => ['onException', 0],
            KernelEvents::RESPONSE => ['onResponse', -4096],
            KernelEvents::TERMINATE => ['onTerminate', 4096],
        ];
    }

    public function onRequest(RequestEvent $event): void
    {
        $request = $event->getRequest();
        if (!$event->isMainRequest() || !$this->config->isEnabled() || \in_array($request->getPathInfo(), self::IGNORED_PATHS, true)) {
            return;
        }

        $headers = [];
        foreach ($request->headers->all() as $name => $values) {
            $headers[$name] = (string) ($values[0] ?? '');
        }
        $parent = TraceContextPropagator::getInstance()->extract($headers);

        $method = $request->getMethod();
        $this->span = $this->tracer->spanBuilder('' !== $method ? $method : 'HTTP')
            ->setSpanKind(SpanKind::KIND_SERVER)
            ->setParent($parent)
            ->setAttribute('http.request.method', $request->getMethod())
            ->setAttribute('url.path', $request->getPathInfo())
            ->setAttribute('url.scheme', $request->getScheme())
            ->setAttribute('server.address', $request->getHost())
            ->setAttribute('user_agent.original', (string) $request->headers->get('User-Agent'))
            ->startSpan();
        $this->scope = $this->span->storeInContext($parent)->activate();
    }

    public function onException(ExceptionEvent $event): void
    {
        if ($event->isMainRequest()) {
            $this->span?->recordException($event->getThrowable());
        }
    }

    public function onResponse(ResponseEvent $event): void
    {
        if (!$event->isMainRequest() || null === $this->span) {
            return;
        }
        $route = $event->getRequest()->attributes->get('_route');
        if (\is_string($route)) {
            // Nom stable (une route, pas une URL) : les traces se regroupent par page.
            $this->span->updateName($event->getRequest()->getMethod().' '.$route);
            $this->span->setAttribute('symfony.route', $route);
        }
        $status = $event->getResponse()->getStatusCode();
        $this->span->setAttribute('http.response.status_code', $status);
        if ($status >= 500) {
            $this->span->setStatus(StatusCode::STATUS_ERROR);
        }
    }

    /** Après l'envoi de la réponse : le visiteur n'attend pas l'export des traces. */
    public function onTerminate(TerminateEvent $event): void
    {
        if (!$event->isMainRequest() || null === $this->span) {
            return;
        }
        $this->scope?->detach();
        $this->span->end();
        $this->span = null;
        $this->scope = null;
    }
}
