<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\Event;
use App\Payment\PaymentGateway;
use App\Repository\EventRepository;
use App\Ticketing\Checkout;
use App\Ticketing\Exception\InvalidCartException;
use App\Ticketing\Exception\SoldOutException;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\EmailType;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Validator\Constraints as Assert;

final class EventController extends AbstractController
{
    #[Route('/', name: 'event_index', methods: ['GET'])]
    public function index(EventRepository $events, ClockInterface $clock): Response
    {
        return $this->render('event/index.html.twig', [
            'events' => $events->findUpcoming($clock->now()),
        ]);
    }

    #[Route('/evenements/{slug}', name: 'event_show', methods: ['GET', 'POST'])]
    public function show(string $slug, Request $request, EventRepository $events, Checkout $checkout, PaymentGateway $paymentGateway, EntityManagerInterface $em): Response
    {
        $event = $events->findOneWithCategories($slug) ?? throw $this->createNotFoundException();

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

                return $this->redirect($paymentGateway->startPayment($order));
            } catch (InvalidCartException $e) {
                $form->addError(new FormError($e->getMessage()));
            } catch (SoldOutException $e) {
                $form->addError(new FormError($e->getMessage().' Les disponibilités ont été mises à jour.'));
                // Le stock a bougé pendant que l'acheteur remplissait le formulaire : on le relit.
                $em->refresh($e->category);
            }
        }

        return $this->render('event/show.html.twig', [
            'event' => $event,
            'form' => $form,
            'max_per_order' => Checkout::MAX_TICKETS_PER_ORDER,
        ], new Response(status: $form->isSubmitted() ? Response::HTTP_UNPROCESSABLE_ENTITY : Response::HTTP_OK));
    }

    /** @return FormInterface<mixed> */
    private function buildOrderForm(Event $event): FormInterface
    {
        $builder = $this->createFormBuilder();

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
