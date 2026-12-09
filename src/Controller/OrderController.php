<?php

declare(strict_types=1);

namespace App\Controller;

use App\Repository\OrderRepository;
use App\Ticketing\TicketPdfRenderer;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Pas de compte client : l'accès à une commande se fait par un jeton secret de 256 bits
 * présent dans l'URL (comme le lien envoyé par e-mail). Voir docs/adr/0003.
 */
#[Route('/commande/{token}', requirements: ['token' => '[A-Za-z0-9_-]{43}'])]
final class OrderController extends AbstractController
{
    #[Route('', name: 'order_show', methods: ['GET'])]
    public function show(string $token, Request $request, OrderRepository $orders): Response
    {
        $order = $orders->findOneByAccessToken($token) ?? throw $this->createNotFoundException();

        $response = $this->render('order/show.html.twig', [
            'order' => $order,
            'payment_cancelled' => 'annule' === $request->query->get('paiement'),
        ]);
        // Le jeton est dans l'URL : on évite qu'il fuie via l'en-tête Referer ou un cache partagé.
        $response->headers->set('Referrer-Policy', 'no-referrer');
        $response->setPrivate();

        return $response;
    }

    #[Route('/billets.pdf', name: 'order_tickets_pdf', methods: ['GET'])]
    public function ticketsPdf(string $token, OrderRepository $orders, TicketPdfRenderer $renderer): Response
    {
        $order = $orders->findOneByAccessToken($token);
        if (null === $order || !$order->isPaid()) {
            throw $this->createNotFoundException();
        }

        $response = new Response($renderer->render($order), headers: ['Content-Type' => 'application/pdf']);
        $response->headers->set('Content-Disposition', HeaderUtils::makeDisposition(
            HeaderUtils::DISPOSITION_ATTACHMENT,
            \sprintf('billets-%s.pdf', $order->getReference()),
        ));
        $response->setPrivate();

        return $response;
    }
}
