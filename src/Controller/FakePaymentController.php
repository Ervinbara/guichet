<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\Order;
use App\Entity\OrderStatus;
use App\Repository\OrderRepository;
use App\Ticketing\PaymentConfirmation;
use Psr\Clock\ClockInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\HttpFoundation\Request;

/** Page de paiement factice, active uniquement quand PAYMENT_GATEWAY=fake. */
#[Route('/paiement-simule/{token}', requirements: ['token' => '[A-Za-z0-9_-]{43}'])]
final class FakePaymentController extends AbstractController
{
    public function __construct(
        private readonly OrderRepository $orders,
        private readonly ClockInterface $clock,
        #[Autowire('%env(PAYMENT_GATEWAY)%')]
        private readonly string $gateway,
    ) {
    }

    #[Route('', name: 'payment_fake', methods: ['GET'])]
    public function show(string $token): Response
    {
        $order = $this->findPendingOrder($token);

        return $this->render('payment/fake.html.twig', ['order' => $order]);
    }

    #[Route('', name: 'payment_fake_pay', methods: ['POST'])]
    public function pay(string $token, Request $request, PaymentConfirmation $confirmation): Response
    {
        if (!$this->isCsrfTokenValid('fake-payment', (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException('Jeton CSRF invalide.');
        }
        $order = $this->findPendingOrder($token);
        $confirmation->confirm($order, 'fake_'.bin2hex(random_bytes(8)));

        return $this->redirectToRoute('order_show', ['token' => $token]);
    }

    private function findPendingOrder(string $token): Order
    {
        if ('fake' !== $this->gateway) {
            throw $this->createNotFoundException();
        }
        $order = $this->orders->findOneByAccessToken($token);
        // Comme chez Stripe : passé le délai, la page de paiement n'est plus disponible.
        if (null === $order || OrderStatus::Pending !== $order->getStatus() || $order->isDueForExpiration($this->clock->now())) {
            throw $this->createNotFoundException();
        }

        return $order;
    }
}
