<?php

declare(strict_types=1);

namespace App\Ticketing;

use App\Entity\Order;
use App\Repository\OrderRepository;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;

/**
 * Rend au stock les places des commandes non payées dans les temps.
 *
 * Chaque commande est traitée dans sa propre courte transaction, ligne verrouillée :
 * si le webhook de paiement arrive au même instant, l'un attend l'autre, et
 * PaymentConfirmation sait gérer une commande expirée juste avant (voir ADR 0004).
 */
final readonly class ReservationExpirer
{
    private const int MAX_BATCHES_PER_RUN = 50;

    public function __construct(
        private EntityManagerInterface $em,
        private OrderRepository $orders,
        private StockReservation $stock,
        private ClockInterface $clock,
        private LoggerInterface $logger,
    ) {
    }

    /** @return int nombre de commandes expirées */
    public function expireDueOrders(int $batchSize = 200): int
    {
        $now = $this->clock->now();
        $expired = 0;

        // Par lots, avec un plafond : une exécution reste courte même après une longue panne.
        for ($batch = 0; $batch < self::MAX_BATCHES_PER_RUN; ++$batch) {
            $ids = $this->orders->findIdsDueForExpiration($now, $batchSize);
            foreach ($ids as $id) {
                if ($this->expireOrderById($id, $now)) {
                    ++$expired;
                }
            }
            // Libère la mémoire : un lot de commandes ne doit pas rester dans l'identity map.
            $this->em->clear();

            if (\count($ids) < $batchSize) {
                break;
            }
        }

        if ($expired > 0) {
            $this->logger->info('{count} commande(s) expirée(s), places rendues au stock.', ['count' => $expired]);
        }

        return $expired;
    }

    /** Fait expirer une commande précise si son délai est dépassé (ex. : webhook « session Stripe expirée »). */
    public function expireIfDue(Order $order): bool
    {
        return $this->expireOrderById((int) $order->getId(), $this->clock->now());
    }

    private function expireOrderById(int $id, \DateTimeImmutable $now): bool
    {
        $connection = $this->em->getConnection();
        $connection->beginTransaction();
        try {
            $order = $this->em->find(Order::class, $id, LockMode::PESSIMISTIC_WRITE);
            if (null === $order) {
                $connection->commit();

                return false;
            }
            // Relue sous verrou : si elle a été payée entre la recherche et le verrou, on n'y touche pas.
            $this->em->refresh($order);
            if (!$order->expire($now)) {
                $connection->commit();

                return false;
            }

            foreach ($order->getLines() as $line) {
                $this->stock->release($line->getCategory(), $line->getQuantity());
            }
            $this->em->flush();
            $connection->commit();
        } catch (\Throwable $e) {
            $connection->rollBack();
            throw $e;
        }

        return true;
    }
}
