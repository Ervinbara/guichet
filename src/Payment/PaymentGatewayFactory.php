<?php

declare(strict_types=1);

namespace App\Payment;

use Psr\Container\ContainerInterface;
use Symfony\Component\DependencyInjection\Attribute\AutowireLocator;

/** Choisit le prestataire selon la variable d'environnement PAYMENT_GATEWAY (fake|stripe). */
final readonly class PaymentGatewayFactory
{
    public function __construct(
        #[AutowireLocator(['fake' => FakePaymentGateway::class, 'stripe' => StripePaymentGateway::class])]
        private ContainerInterface $gateways,
    ) {
    }

    public function create(string $name): PaymentGateway
    {
        if (!$this->gateways->has($name)) {
            throw new \InvalidArgumentException(\sprintf('Prestataire de paiement inconnu : « %s » (attendu : fake ou stripe).', $name));
        }

        /** @var PaymentGateway */
        return $this->gateways->get($name);
    }
}
