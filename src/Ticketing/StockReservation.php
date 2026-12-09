<?php

declare(strict_types=1);

namespace App\Ticketing;

use App\Entity\TicketCategory;
use Doctrine\DBAL\Connection;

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
    public function __construct(private Connection $connection)
    {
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

        return 1 === $affected;
    }

    public function release(TicketCategory $category, int $quantity): void
    {
        $this->connection->executeStatement(
            'UPDATE ticket_category SET reserved = reserved - :qty WHERE id = :id AND reserved >= :qty',
            ['qty' => $quantity, 'id' => $category->getId()],
        );
    }
}
