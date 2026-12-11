<?php

declare(strict_types=1);

namespace App\MessageHandler;

use App\Live\AvailabilityTopic;
use App\Message\PublishAvailability;
use Doctrine\DBAL\Connection;
use Symfony\Component\Mercure\HubInterface;
use Symfony\Component\Mercure\Update;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Lit les places restantes au moment du traitement (pas au moment de l'achat) et les
 * diffuse par Mercure. Comme les messages d'un même événement sont fusionnés en attente,
 * une rafale de 5 000 réservations ne produit qu'une poignée de diffusions, toutes justes.
 */
#[AsMessageHandler]
final readonly class PublishAvailabilityHandler
{
    public function __construct(
        private Connection $connection,
        private HubInterface $hub,
    ) {
    }

    public function __invoke(PublishAvailability $message): void
    {
        $rows = $this->connection->fetchAllAssociative(
            'SELECT c.id, c.quota - c.reserved AS available, e.slug
               FROM ticket_category c JOIN event e ON e.id = c.event_id
              WHERE c.event_id = :event',
            ['event' => $message->eventId],
        );
        if ([] === $rows) {
            return;
        }

        $categories = [];
        $slug = null;
        foreach ($rows as $row) {
            ['id' => $id, 'available' => $available, 'slug' => $slug] = $row;
            if (!is_numeric($id) || !is_numeric($available) || !\is_string($slug)) {
                throw new \UnexpectedValueException('Ligne de catégorie inattendue.');
            }
            $categories[(string) $id] = max(0, (int) $available);
        }
        $this->hub->publish(new Update(
            AvailabilityTopic::for($slug),
            json_encode(['slug' => $slug, 'remaining' => array_sum($categories), 'categories' => $categories], \JSON_THROW_ON_ERROR),
        ));
    }
}
