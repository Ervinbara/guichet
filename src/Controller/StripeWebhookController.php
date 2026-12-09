<?php

declare(strict_types=1);

namespace App\Controller;

use App\Repository\OrderRepository;
use App\Ticketing\PaymentConfirmation;
use App\Ticketing\ReservationExpirer;
use Psr\Log\LoggerInterface;
use Stripe\Checkout\Session;
use Stripe\Exception\SignatureVerificationException;
use Stripe\Webhook;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Reçoit les notifications de Stripe. C'est la seule source de vérité du paiement :
 * la redirection du navigateur vers success_url peut ne jamais arriver (onglet fermé,
 * coupure réseau), le webhook, lui, est renvoyé par Stripe jusqu'à ce qu'on réponde 2xx.
 */
#[AsController]
final readonly class StripeWebhookController
{
    public function __construct(
        private OrderRepository $orders,
        private PaymentConfirmation $confirmation,
        private ReservationExpirer $expirer,
        private LoggerInterface $logger,
        #[Autowire('%env(STRIPE_WEBHOOK_SECRET)%')]
        private string $webhookSecret,
    ) {
    }

    #[Route('/webhooks/stripe', name: 'webhook_stripe', methods: ['POST'])]
    public function __invoke(Request $request): Response
    {
        if ('' === $this->webhookSecret) {
            return new Response('Webhook Stripe non configuré.', Response::HTTP_SERVICE_UNAVAILABLE);
        }

        try {
            $event = Webhook::constructEvent(
                $request->getContent(),
                (string) $request->headers->get('Stripe-Signature'),
                $this->webhookSecret,
            );
        } catch (SignatureVerificationException|\UnexpectedValueException) {
            return new Response('Signature invalide.', Response::HTTP_BAD_REQUEST);
        }

        $handled = ['checkout.session.completed', 'checkout.session.async_payment_succeeded', 'checkout.session.expired'];
        if (!\in_array($event->type, $handled, true)) {
            return new Response(status: Response::HTTP_NO_CONTENT);
        }

        /** @var Session $session */
        $session = $event->data->object;
        $reference = $session->metadata['order_reference'] ?? null;
        $order = \is_string($reference) ? $this->orders->findOneBy(['reference' => $reference]) : null;
        if (null === $order) {
            // On répond 2xx : renvoyer ce webhook ne ferait pas apparaître la commande.
            $this->logger->error('Webhook Stripe pour une commande inconnue : {reference}.', ['reference' => $reference, 'stripe_event' => $event->id]);

            return new Response(status: Response::HTTP_NO_CONTENT);
        }

        if ('checkout.session.expired' === $event->type) {
            // L'acheteur a abandonné : on libère ses places sans attendre la tâche planifiée.
            $this->expirer->expireIfDue($order);

            return new Response(status: Response::HTTP_NO_CONTENT);
        }

        if (Session::PAYMENT_STATUS_PAID !== $session->payment_status) {
            // Paiement différé (virement, SEPA...) : on attendra async_payment_succeeded.
            return new Response(status: Response::HTTP_NO_CONTENT);
        }

        $paymentReference = \is_string($session->payment_intent) ? $session->payment_intent : (string) $session->id;
        $this->confirmation->confirm($order, $paymentReference);

        return new Response(status: Response::HTTP_NO_CONTENT);
    }
}
