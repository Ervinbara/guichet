<?php

declare(strict_types=1);

namespace App\Ticketing;

use App\Entity\Event;
use App\Entity\Order;
use App\Ticketing\Exception\InvalidCartException;
use App\Ticketing\Exception\SoldOutException;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Transforme un panier en commande « en attente de paiement » et bloque les places.
 *
 * Tout se fait dans une transaction : si la 2e catégorie est épuisée, la réservation
 * de la 1re est annulée avec le reste (pas de places « fantômes » bloquées).
 */
final readonly class Checkout
{
    public const int MAX_TICKETS_PER_ORDER = 10;

    public function __construct(
        private EntityManagerInterface $em,
        private StockReservation $stock,
        private ClockInterface $clock,
        #[Autowire('%app.order_ttl_minutes%')]
        private int $orderTtlMinutes,
    ) {
    }

    /**
     * @param array<int, int> $quantities quantité demandée, indexée par id de catégorie
     *
     * @throws InvalidCartException
     * @throws SoldOutException
     */
    public function placeOrder(Event $event, array $quantities, string $email): Order
    {
        $quantities = array_filter($quantities, static fn (int $qty): bool => $qty > 0);
        if ([] === $quantities) {
            throw new InvalidCartException('Choisissez au moins une place.');
        }
        if (array_sum($quantities) > self::MAX_TICKETS_PER_ORDER) {
            throw new InvalidCartException(\sprintf('%d places maximum par commande.', self::MAX_TICKETS_PER_ORDER));
        }

        $now = $this->clock->now();
        $order = new Order($event, $email, $now, $now->modify(\sprintf('+%d minutes', $this->orderTtlMinutes)));

        $connection = $this->em->getConnection();
        $connection->beginTransaction();
        try {
            foreach ($event->getCategories() as $category) {
                $quantity = $quantities[(int) $category->getId()] ?? 0;
                if (0 === $quantity) {
                    continue;
                }
                if (!$this->stock->reserve($category, $quantity)) {
                    throw new SoldOutException($category, $quantity);
                }
                $order->addLine($category, $quantity);
            }

            if ($order->getLines()->isEmpty()) {
                throw new InvalidCartException('Les places demandées ne correspondent pas à cet événement.');
            }

            $this->em->persist($order);
            $this->em->flush();
            $connection->commit();
        } catch (\Throwable $e) {
            $connection->rollBack();
            throw $e;
        }

        return $order;
    }
}
