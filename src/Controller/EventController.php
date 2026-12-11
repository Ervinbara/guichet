<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\Event;
use App\Payment\PaymentGateway;
use App\Repository\EventRepository;
use App\Ticketing\Checkout;
use App\Ticketing\Exception\InvalidCartException;
use App\Ticketing\Exception\SoldOutException;
use App\WaitingRoom\WaitingRoom;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\EmailType;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\Cache;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Validator\Constraints as Assert;

final class EventController extends AbstractController
{
    /*
     * Pages publiques identiques pour tous : en cache partagé 2 secondes. Même avec des milliers
     * de visiteurs par seconde, la base ne les calcule qu'une fois toutes les 2 secondes.
     * Les disponibilités affichées sont donc indicatives ; seule la réservation fait foi.
     */
    #[Route('/', name: 'event_index', methods: ['GET'])]
    #[Cache(public: true, maxage: 0, smaxage: 2, staleWhileRevalidate: 10)]
    public function index(EventRepository $events, ClockInterface $clock): Response
    {
        return $this->render('event/index.html.twig', [
            'events' => $events->findUpcoming($clock->now()),
        ]);
    }

    #[Route('/evenements/{slug}', name: 'event_show', methods: ['GET'])]
    #[Cache(public: true, maxage: 0, smaxage: 2, staleWhileRevalidate: 10)]
    public function show(string $slug, EventRepository $events): Response
    {
        return $this->render('event/show.html.twig', [
            'event' => $events->findOneWithCategories($slug) ?? throw $this->createNotFoundException(),
        ]);
    }

    #[Route('/evenements/{slug}/reserver', name: 'event_book', methods: ['GET', 'POST'])]
    public function book(
        string $slug,
        Request $request,
        EventRepository $events,
        Checkout $checkout,
        PaymentGateway $paymentGateway,
        EntityManagerInterface $em,
        WaitingRoom $waitingRoom,
        #[Autowire(service: 'limiter.checkout_ip')] RateLimiterFactoryInterface $checkoutLimiter,
    ): Response {
        if ($request->isMethod('POST')) {
            $limit = $checkoutLimiter->create($request->getClientIp())->consume();
            if (!$limit->isAccepted()) {
                throw new TooManyRequestsHttpException(max(1, $limit->getRetryAfter()->getTimestamp() - time()));
            }
        }

        $event = $events->findOneWithCategories($slug) ?? throw $this->createNotFoundException();

        $visitorId = null;
        if ($event->isWaitingRoomEnabled()) {
            $visitorId = WaitingRoomController::visitorId($request);
            if (null === $visitorId || !$waitingRoom->isAdmitted($slug, $visitorId)) {
                return $this->redirectToRoute('waiting_room', ['slug' => $slug], Response::HTTP_SEE_OTHER);
            }
            if (0 === $event->getRemainingSeats()) {
                $waitingRoom->markSoldOut($slug);
                $waitingRoom->leave($slug, $visitorId);

                return $this->redirectToRoute('waiting_room', ['slug' => $slug], Response::HTTP_SEE_OTHER);
            }
        }

        $form = $this->buildOrderForm($event);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $quantities = [];
            foreach ($event->getCategories() as $category) {
                $quantity = $form->get('qty_'.$category->getId())->getData();
                $quantities[(int) $category->getId()] = \is_int($quantity) ? $quantity : 0;
            }
            $email = $form->get('email')->getData();

            try {
                $order = $checkout->placeOrder($event, $quantities, \is_string($email) ? $email : '');
                if (null !== $visitorId) {
                    $waitingRoom->leave($slug, $visitorId);
                }

                return $this->redirect($paymentGateway->startPayment($order));
            } catch (InvalidCartException $e) {
                $form->addError(new FormError($e->getMessage()));
            } catch (SoldOutException $e) {
                $form->addError(new FormError($e->getMessage().' Les disponibilités ont été mises à jour.'));
                // Le stock a bougé pendant que l'acheteur remplissait le formulaire : on le relit.
                $em->refresh($e->category);
            }
        }

        return $this->render('event/book.html.twig', [
            'event' => $event,
            'form' => $form,
            'max_per_order' => Checkout::MAX_TICKETS_PER_ORDER,
        ], new Response(
            status: $form->isSubmitted() ? Response::HTTP_UNPROCESSABLE_ENTITY : Response::HTTP_OK,
            headers: ['Cache-Control' => 'no-store'],
        ));
    }

    /** @return FormInterface<mixed> */
    private function buildOrderForm(Event $event): FormInterface
    {
        // Jeton CSRF sans session (vérifié par l'en-tête Origin, voir csrf.yaml) : sous une
        // vente flash, aucun acheteur ne doit dépendre d'une session côté serveur. Explicite,
        // car Symfony n'applique l'identifiant par défaut qu'aux classes de formulaire.
        $builder = $this->createFormBuilder(options: ['csrf_token_id' => 'submit']);

        // Le formulaire ne vérifie PAS le stock : entre l'affichage et l'envoi, il peut changer.
        // Seule la réservation atomique (Checkout) fait foi ; ici on borne juste la saisie.
        $range = range(0, Checkout::MAX_TICKETS_PER_ORDER);
        foreach ($event->getCategories() as $category) {
            $builder->add('qty_'.$category->getId(), ChoiceType::class, [
                'label' => $category->getName(),
                'choices' => array_combine($range, $range),
                'data' => 0,
                'attr' => $category->isSoldOut() ? ['disabled' => 'disabled'] : [],
            ]);
        }

        return $builder
            ->add('email', EmailType::class, [
                'label' => 'E-mail (les billets y seront envoyés)',
                'constraints' => [new Assert\NotBlank(), new Assert\Email(), new Assert\Length(max: 180)],
            ])
            ->getForm();
    }
}
