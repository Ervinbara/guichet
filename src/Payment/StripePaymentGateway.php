<?php

declare(strict_types=1);

namespace App\Payment;

use App\Entity\Order;
use Stripe\StripeClient;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * Paiement via Stripe Checkout (page de paiement hébergée par Stripe : aucune donnée
 * de carte ne transite par nos serveurs, le périmètre PCI-DSS reste minimal).
 * La confirmation arrive ensuite par webhook (StripeWebhookController).
 */
final class StripePaymentGateway implements PaymentGateway
{
    private ?StripeClient $client = null;

    public function __construct(
        private readonly UrlGeneratorInterface $urlGenerator,
        #[Autowire('%env(STRIPE_SECRET_KEY)%')]
        private readonly string $secretKey,
    ) {
    }

    public function startPayment(Order $order): string
    {
        $lineItems = [];
        foreach ($order->getLines() as $line) {
            $lineItems[] = [
                'quantity' => $line->getQuantity(),
                'price_data' => [
                    'currency' => strtolower($order->getCurrency()),
                    'unit_amount' => $line->getUnitPriceCents(),
                    'product_data' => [
                        'name' => \sprintf('%s · %s', $order->getEvent()->getName(), $line->getCategory()->getName()),
                    ],
                ],
            ];
        }

        $orderUrl = $this->urlGenerator->generate('order_show', ['token' => $order->getAccessToken()], UrlGeneratorInterface::ABSOLUTE_URL);

        $session = $this->client()->checkout->sessions->create([
            'mode' => 'payment',
            'customer_email' => $order->getEmail(),
            'client_reference_id' => $order->getReference(),
            'metadata' => ['order_reference' => $order->getReference()],
            'line_items' => $lineItems,
            // La session Stripe expire en même temps que la réservation des places.
            'expires_at' => $order->getExpiresAt()->getTimestamp(),
            'success_url' => $orderUrl,
            'cancel_url' => $orderUrl.'?paiement=annule',
        ], [
            // Rejouer la requête (timeout réseau, double clic) ne crée pas une 2e session.
            'idempotency_key' => 'checkout-'.$order->getReference(),
        ]);

        return (string) $session->url;
    }

    public function refund(Order $order): string
    {
        $paymentIntent = $order->getPaymentReference();
        if (null === $paymentIntent || !str_starts_with($paymentIntent, 'pi_')) {
            throw new \LogicException(\sprintf('Commande %s : aucun paiement Stripe à rembourser.', $order->getReference()));
        }

        $refund = $this->client()->refunds->create(
            ['payment_intent' => $paymentIntent, 'metadata' => ['order_reference' => $order->getReference()]],
            // Un nouvel essai après une coupure réseau ne rembourse pas une seconde fois.
            ['idempotency_key' => 'refund-'.$order->getReference()],
        );

        return $refund->id;
    }

    private function client(): StripeClient
    {
        if ('' === $this->secretKey) {
            throw new \LogicException('STRIPE_SECRET_KEY est vide : renseignez-la ou utilisez PAYMENT_GATEWAY=fake.');
        }

        return $this->client ??= new StripeClient($this->secretKey);
    }
}
