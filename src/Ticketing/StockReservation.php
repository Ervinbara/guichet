<?php

declare(strict_types=1);

namespace App\Ticketing;

use App\Entity\TicketCategory;
use App\Message\PublishAvailability;
use Doctrine\DBAL\Connection;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DeduplicateStamp;
use Symfony\Component\Messenger\Stamp\DelayStamp;

/**
 * Réserve des places sans survente possible.
 *
 * La vérification du stock et la décrémentation se font dans UNE seule requête
 * UPDATE conditionnelle. La base de données sérialise les écritures sur la ligne :
 * deux acheteurs simultanés ne peuvent pas « voir » la même dernière place.
 * C'est plus simple et plus rapide qu'un SELECT ... FOR UPDATE suivi d'un UPDATE
 * (un seul aller-retour, verrou tenu le moins longtemps possible). Voir docs/adr/0002.
 */
final readonly class StockReservation
{
    /** Délai de regroupement des mises à jour en direct : au plus une diffusion par événement sur cette durée. */
    private const LIVE_UPDATE_WINDOW_MS = 500;

    public function __construct(
        private Connection $connection,
        private MessageBusInterface $bus,
    ) {
    }

    public function reserve(TicketCategory $category, int $quantity): bool
    {
        if ($quantity < 1) {
            throw new \InvalidArgumentException('La quantité doit être au moins 1.');
        }

        $affected = $this->connection->executeStatement(
            'UPDATE ticket_category SET reserved = reserved + :qty WHERE id = :id AND reserved + :qty <= quota',
            ['qty' => $quantity, 'id' => $category->getId()],
        );

        if (1 !== $affected) {
            return false;
        }
        $this->announceChange($category);

        return true;
    }

    public function release(TicketCategory $category, int $quantity): void
    {
        $this->connection->executeStatement(
            'UPDATE ticket_category SET reserved = reserved - :qty WHERE id = :id AND reserved >= :qty',
            ['qty' => $quantity, 'id' => $category->getId()],
        );
        $this->announceChange($category);
    }

    /**
     * Demande une diffusion des places restantes. Tant qu'une demande pour cet événement attend
     * dans la file, les suivantes sont ignorées (DeduplicateStamp) : en pleine vente flash, des
     * milliers de réservations par seconde donnent deux diffusions par seconde, pas des milliers.
     */
    private function announceChange(TicketCategory $category): void
    {
        $eventId = (int) $category->getEvent()->getId();
        $this->bus->dispatch(new PublishAvailability($eventId), [
            new DeduplicateStamp('live-availability-'.$eventId, ttl: 30, onlyDeduplicateInQueue: true),
            new DelayStamp(self::LIVE_UPDATE_WINDOW_MS),
        ]);
    }
}
