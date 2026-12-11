<?php

declare(strict_types=1);

namespace App\Observability;

use OpenTelemetry\API\Common\Time\Clock;
use OpenTelemetry\API\Trace\NoopTracerProvider;
use OpenTelemetry\API\Trace\TracerProviderInterface;
use OpenTelemetry\Contrib\Otlp\OtlpHttpTransportFactory;
use OpenTelemetry\Contrib\Otlp\SpanExporter;
use OpenTelemetry\SDK\Common\Attribute\Attributes;
use OpenTelemetry\SDK\Resource\ResourceInfo;
use OpenTelemetry\SDK\Resource\ResourceInfoFactory;
use OpenTelemetry\SDK\Trace\Sampler\ParentBased;
use OpenTelemetry\SDK\Trace\Sampler\TraceIdRatioBasedSampler;
use OpenTelemetry\SDK\Trace\SpanProcessor\BatchSpanProcessor;
use OpenTelemetry\SDK\Trace\TracerProvider;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Construit le fournisseur de traces à partir des variables OTEL_* standard.
 *
 * Désactivé par défaut (OTEL_SDK_DISABLED=true) : les tests et le benchmark tournent
 * sans traçage. Docker Compose l'active et envoie les traces à Jaeger.
 */
final readonly class TracerProviderFactory
{
    public function __construct(
        #[Autowire('%env(bool:OTEL_SDK_DISABLED)%')]
        private bool $disabled,
        #[Autowire('%env(OTEL_EXPORTER_OTLP_ENDPOINT)%')]
        private string $endpoint,
        #[Autowire('%env(OTEL_SERVICE_NAME)%')]
        private string $serviceName,
        #[Autowire('%env(float:OTEL_TRACES_SAMPLER_ARG)%')]
        private float $sampleRatio,
        #[Autowire('%kernel.environment%')]
        private string $environment,
    ) {
    }

    public function isEnabled(): bool
    {
        return !$this->disabled;
    }

    public function create(): TracerProviderInterface
    {
        if ($this->disabled) {
            return new NoopTracerProvider();
        }

        $transport = (new OtlpHttpTransportFactory())->create(rtrim($this->endpoint, '/').'/v1/traces', 'application/json', timeout: 2.0, maxRetries: 1);

        return new TracerProvider(
            // Envoi par lots : les spans partent en arrière-plan, pas à chaque requête SQL.
            new BatchSpanProcessor(new SpanExporter($transport), Clock::getDefault(), scheduledDelayMillis: 1000),
            // Échantillonnage : 1.0 en démo ; en production, 0.05 suffit souvent.
            // ParentBased : une trace commencée chez un appelant reste entière.
            new ParentBased(new TraceIdRatioBasedSampler($this->sampleRatio)),
            ResourceInfoFactory::emptyResource()->merge(ResourceInfo::create(Attributes::create([
                'service.name' => $this->serviceName,
                'deployment.environment.name' => $this->environment,
            ]))),
        );
    }
}
