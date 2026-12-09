<?php

declare(strict_types=1);

namespace App\Ticketing;

use App\Entity\Order;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;

/**
 * Point d'entrée unique quand un paiement est confirmé (webhook Stripe, paiement simulé...).
 *
 * Les prestataires de paiement peuvent envoyer le même webhook plusieurs fois, parfois en
 * parallèle. La ligne de la commande est verrouillée (SELECT ... FOR UPDATE) puis relue :
 * un seul des appels concurrents émet les billets, les autres ne font rien.
 */
final readonly class PaymentConfirmation
{
    public function __construct(
        private EntityManagerInterface $em,
        private TicketIssuer $ticketIssuer,
        private ClockInterface $clock,
        private LoggerInterface $logger,
    ) {
    }

    /** @return bool true si la commande vient d'être payée, false si elle l'était déjà */
    public function confirm(Order $order, string $paymentReference): bool
    {
        $connection = $this->em->getConnection();
        $connection->beginTransaction();
        try {
            $this->em->refresh($order, LockMode::PESSIMISTIC_WRITE);

            $now = $this->clock->now();
            if (!$order->markPaid($paymentReference, $now)) {
                $connection->commit();
                $this->logger->info('Paiement déjà enregistré pour la commande {reference}.', ['reference' => $order->getReference()]);

                return false;
            }

            $this->ticketIssuer->issue($order, $now);
            $this->em->flush();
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
}
