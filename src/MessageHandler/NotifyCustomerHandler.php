<?php

declare(strict_types=1);

namespace App\MessageHandler;

use App\Entity\Order;
use App\Entity\OrderStatus;
use App\Message\NotifyCustomer;
use App\Ticketing\TicketPdfRenderer;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bridge\Twig\Mime\TemplatedEmail;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Envoie l'e-mail qui correspond au statut de la commande.
 *
 * Générer le PDF et parler au serveur SMTP prend du temps et peut échouer : ce travail se fait
 * en arrière-plan, avec nouveaux essais, pour que l'acheteur n'attende jamais derrière.
 * Livraison « au moins une fois » : si le processus tombe entre l'envoi et l'enregistrement,
 * l'e-mail peut partir deux fois, mais jamais zéro.
 */
#[AsMessageHandler]
final readonly class NotifyCustomerHandler
{
    public function __construct(
        private EntityManagerInterface $em,
        private MailerInterface $mailer,
        private TicketPdfRenderer $pdfRenderer,
        #[Autowire('%env(MAILER_FROM)%')]
        private string $from,
    ) {
    }

    public function __invoke(NotifyCustomer $message): void
    {
        $order = $this->em->find(Order::class, $message->orderId);
        if (null === $order || !$order->needsCustomerNotification()) {
            return;
        }

        $email = (new TemplatedEmail())
            ->from($this->from)
            ->to($order->getEmail())
            ->context(['order' => $order]);

        if (OrderStatus::Paid === $order->getStatus()) {
            $email
                ->subject(\sprintf('Vos billets · %s · %s', $order->getEvent()->getName(), $order->getReference()))
                ->htmlTemplate('email/tickets.html.twig')
                ->textTemplate('email/tickets.txt.twig')
                ->attach($this->pdfRenderer->render($order), \sprintf('billets-%s.pdf', $order->getReference()), 'application/pdf');
        } else {
            $email
                ->subject(\sprintf('Remboursement · %s · %s', $order->getEvent()->getName(), $order->getReference()))
                ->htmlTemplate('email/refund.html.twig')
                ->textTemplate('email/refund.txt.twig');
        }

        $this->mailer->send($email);

        $order->markCustomerNotified();
        $this->em->flush();
    }
}
