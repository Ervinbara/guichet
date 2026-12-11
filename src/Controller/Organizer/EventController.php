<?php

declare(strict_types=1);

namespace App\Controller\Organizer;

use App\Backoffice\CategoryDraft;
use App\Backoffice\EventDraft;
use App\Backoffice\EventEditor;
use App\Backoffice\SalesReport;
use App\Backoffice\TicketCheck;
use App\Entity\Event;
use App\Entity\Organizer;
use App\Form\EventDraftType;
use App\Repository\EventRepository;
use App\Repository\OrderRepository;
use App\Security\EventVoter;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/** Espace organisateur : ses événements, leurs ventes, le contrôle à l'entrée. */
#[Route('/organisateur')]
final class EventController extends AbstractController
{
    #[Route('', name: 'organizer_dashboard', methods: ['GET'])]
    public function dashboard(#[CurrentUser] Organizer $organizer, EventRepository $events, SalesReport $sales): Response
    {
        $managed = $events->findManagedBy($organizer);

        return $this->render('organizer/dashboard.html.twig', [
            'events' => $managed,
            'summaries' => $sales->summaries($managed),
        ]);
    }

    #[Route('/evenements/nouveau', name: 'organizer_event_new', methods: ['GET', 'POST'])]
    public function new(Request $request, #[CurrentUser] Organizer $organizer, EventEditor $editor): Response
    {
        $draft = new EventDraft();
        $draft->categories[] = new CategoryDraft();
        $form = $this->createForm(EventDraftType::class, $draft)->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $event = $editor->create($draft, $organizer);
            $this->addFlash('success', 'Événement créé : la billetterie est ouverte.');

            return $this->redirectToRoute('organizer_event', ['id' => $event->getId()], Response::HTTP_SEE_OTHER);
        }

        return $this->render('organizer/event_form.html.twig', ['form' => $form, 'event' => null], new Response(status: $form->isSubmitted() ? 422 : 200));
    }

    #[Route('/evenements/{id}', name: 'organizer_event', requirements: ['id' => '\d+'], methods: ['GET'])]
    #[IsGranted(EventVoter::MANAGE, subject: 'event')]
    public function show(Event $event, SalesReport $sales, OrderRepository $orders): Response
    {
        return $this->render('organizer/event.html.twig', [
            'event' => $event,
            'report' => $sales->forEvent($event),
            'orders' => $orders->findBy(['event' => $event], ['createdAt' => 'DESC'], 15),
        ]);
    }

    #[Route('/evenements/{id}/modifier', name: 'organizer_event_edit', requirements: ['id' => '\d+'], methods: ['GET', 'POST'])]
    #[IsGranted(EventVoter::MANAGE, subject: 'event')]
    public function edit(Event $event, Request $request, EventEditor $editor): Response
    {
        $draft = EventDraft::fromEvent($event);
        $form = $this->createForm(EventDraftType::class, $draft)->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $refused = $editor->update($event, $draft);
            if ([] === $refused) {
                $this->addFlash('success', 'Modifications enregistrées.');
            } else {
                $this->addFlash('warning', \sprintf(
                    'Enregistré, sauf le nombre de places de : %s. Il ne peut pas descendre sous les places déjà vendues ou réservées.',
                    implode(', ', $refused),
                ));
            }

            return $this->redirectToRoute('organizer_event', ['id' => $event->getId()], Response::HTTP_SEE_OTHER);
        }

        return $this->render('organizer/event_form.html.twig', ['form' => $form, 'event' => $event], new Response(status: $form->isSubmitted() ? 422 : 200));
    }

    #[Route('/evenements/{id}/controle', name: 'organizer_scan', requirements: ['id' => '\d+'], methods: ['GET'])]
    #[IsGranted(EventVoter::MANAGE, subject: 'event')]
    public function scanner(Event $event): Response
    {
        return $this->render('organizer/scan.html.twig', ['event' => $event]);
    }

    #[Route('/evenements/{id}/controle', name: 'organizer_scan_check', requirements: ['id' => '\d+'], methods: ['POST'], format: 'json')]
    #[IsGranted(EventVoter::MANAGE, subject: 'event')]
    public function check(Event $event, Request $request, TicketCheck $tickets, CsrfTokenManagerInterface $csrf): JsonResponse
    {
        if (!$csrf->isTokenValid(new CsrfToken('scan', (string) $request->headers->get('X-CSRF-Token')))) {
            return $this->json(['message' => 'Session expirée : rechargez la page.'], Response::HTTP_FORBIDDEN);
        }
        $payload = $request->getPayload()->getString('payload');
        if ('' === $payload || \strlen($payload) > 200) {
            return $this->json(['message' => 'QR code illisible.'], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        return $this->json($tickets->check($payload, $event)->toArray());
    }
}
