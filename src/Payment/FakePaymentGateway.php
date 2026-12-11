<?php

declare(strict_types=1);

namespace App\Payment;

use App\Entity\Order;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/** Paiement simulé : permet de faire tourner la démo et les tests sans compte Stripe. */
final readonly class FakePaymentGateway implements PaymentGateway
{
    public function __construct(private UrlGeneratorInterface $urlGenerator)
    {
    }

    public function startPayment(Order $order): string
    {
        return $this->urlGenerator->generate('payment_fake', ['token' => $order->getAccessToken()]);
    }

    public function refund(Order $order): string
    {
        return 'fake_refund_'.$order->getReference();
    }
}
