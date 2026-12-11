<?php

declare(strict_types=1);

namespace App\Backoffice;

use App\Entity\TicketCategory;
use App\Message\PublishAvailability;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Change le nombre de places d'une catégorie pendant que la vente continue.
 *
 * Une seule requête conditionnelle : le nouveau quota n'est accepté que s'il reste au
 * moins égal aux places déjà réservées ou vendues *au moment de l'écriture*. Lire le
 * compteur puis écrire laisserait passer les achats arrivés entre les deux.
 */
final readonly class CategoryQuota
{
    public function __construct(
        private Connection $connection,
        private EntityManagerInterface $em,
        private MessageBusInterface $bus,
    ) {
    }

    /** @return bool false si des places au-delà du nouveau quota sont déjà prises */
    public function change(TicketCategory $category, int $quota): bool
    {
        if ($quota < 0) {
            throw new \InvalidArgumentException('Le quota doit être positif.');
        }
        if ($quota === $category->getQuota()) {
            return true;
        }

        $changed = 1 === $this->connection->executeStatement(
            'UPDATE ticket_category SET quota = :quota WHERE id = :id AND reserved <= :quota',
            ['quota' => $quota, 'id' => $category->getId()],
        );
        $this->em->refresh($category);

        if ($changed) {
            $this->bus->dispatch(new PublishAvailability((int) $category->getEvent()->getId()));
        }

        return $changed;
    }
}
