<?php

declare(strict_types=1);

namespace App\Ticketing;

use App\Entity\Order;
use App\Entity\OrderStatus;
use App\Message\NotifyCustomer;
use App\Message\RefundOrder;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Point d'entrée unique quand un paiement est confirmé (webhook Stripe, paiement simulé...).
 *
 * Les prestataires de paiement peuvent envoyer le même webhook plusieurs fois, parfois en
 * parallèle. La ligne de la commande est verrouillée (SELECT ... FOR UPDATE) puis relue :
 * un seul des appels concurrents émet les billets, les autres ne font rien.
 *
 * Les suites (e-mail avec les billets, remboursement) sont confiées à la file de messages
 * DANS la même transaction : la file est une table de la même base (« outbox »). Billets
 * émis et e-mail programmé sont donc enregistrés ensemble, ou pas du tout.
 */
final readonly class PaymentConfirmation
{
    public function __construct(
        private EntityManagerInterface $em,
        private TicketIssuer $ticketIssuer,
        private StockReservation $stock,
        private ClockInterface $clock,
        private LoggerInterface $logger,
        private MessageBusInterface $bus,
    ) {
    }

    /** @return bool true si la commande vient d'être payée, false sinon (déjà payée, ou paiement à rembourser) */
    public function confirm(Order $order, string $paymentReference): bool
    {
        $connection = $this->em->getConnection();
        $connection->beginTransaction();
        try {
            $this->em->refresh($order, LockMode::PESSIMISTIC_WRITE);

            if (OrderStatus::Expired === $order->getStatus() && !$this->reserveAgain($order, $paymentReference)) {
                $this->em->flush();
                $connection->commit();

                return false;
            }

            $now = $this->clock->now();
            if (!$order->markPaid($paymentReference, $now)) {
                $connection->commit();
                $this->logger->info('Paiement déjà enregistré pour la commande {reference}.', ['reference' => $order->getReference()]);

                return false;
            }

            $this->ticketIssuer->issue($order, $now);
            $this->em->flush();
            $this->bus->dispatch(new NotifyCustomer((int) $order->getId()));
            $connection->commit();
        } catch (\Throwable $e) {
            $connection->rollBack();
            throw $e;
        }

        $this->logger->info('Commande {reference} payée, {count} billet(s) émis.', [
            'reference' => $order->getReference(),
            'count' => $order->getTickets()->count(),
        ]);

        return true;
    }

    /**
     * Paiement arrivé après l'expiration (webhook retardé, paiement validé à la dernière seconde).
     * L'argent est encaissé : on tente de reprendre les mêmes places. Si elles ont été revendues
     * entre-temps, la commande passe en remboursement : jamais de survente, jamais d'argent perdu.
     */
    private function reserveAgain(Order $order, string $paymentReference): bool
    {
        $connection = $this->em->getConnection();
        // Point de sauvegarde : si une catégorie manque, on annule seulement les re-réservations.
        $connection->createSavepoint('late_payment');

        foreach ($order->getLines() as $line) {
            if (!$this->stock->reserve($line->getCategory(), $line->getQuantity())) {
                $connection->rollbackSavepoint('late_payment');
                $order->markRefundRequired($paymentReference);
                $this->bus->dispatch(new RefundOrder((int) $order->getId()));
                $this->logger->critical('Paiement tardif pour la commande {reference} : places revendues, remboursement nécessaire.', [
                    'reference' => $order->getReference(),
                    'payment_reference' => $paymentReference,
                ]);

                return false;
            }
        }

        $connection->releaseSavepoint('late_payment');
        $order->reinstateAfterLatePayment();
        $this->logger->warning('Paiement tardif pour la commande {reference} : places de nouveau réservées.', ['reference' => $order->getReference()]);

        return true;
    }
}
