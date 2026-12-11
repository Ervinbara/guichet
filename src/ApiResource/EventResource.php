<?php

declare(strict_types=1);

namespace App\ApiResource;

use ApiPlatform\Metadata\ApiProperty;
use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\OpenApi\Model\Operation;
use App\Entity\Event;
use App\State\EventProvider;

/**
 * Catalogue public, en lecture seule : pour un comparateur, une appli mobile ou un
 * partenaire. Une ressource dédiée plutôt que l'entité : l'API n'expose que ce qui est
 * public (ni organisateur, ni compteurs internes) et peut évoluer sans toucher au modèle.
 */
#[ApiResource(
    shortName: 'Event',
    description: 'Événement à venir et ses places disponibles',
    operations: [
        new GetCollection(openapi: new Operation(summary: 'Événements à venir', description: 'Du plus proche au plus lointain, avec les places disponibles par catégorie.')),
        new Get(openapi: new Operation(summary: 'Un événement', description: 'Par son identifiant public (slug), celui de l\'adresse de sa page.')),
    ],
    paginationEnabled: false,
    provider: EventProvider::class,
    // Mêmes règles que les pages : 2 s en cache partagé, absorbe les pics de lecture.
    cacheHeaders: ['public' => true, 'max_age' => 2, 'shared_max_age' => 2],
)]
final readonly class EventResource
{
    /** @param list<CategoryResource> $categories */
    public function __construct(
        #[ApiProperty(identifier: true, example: 'nuit-electro-lyon')]
        public string $slug,
        public string $name,
        public string $venue,
        public string $city,
        public \DateTimeImmutable $startsAt,
        public string $description,
        #[ApiProperty(description: 'La vente passe par une salle d\'attente virtuelle')]
        public bool $waitingRoom,
        public int $remainingSeats,
        #[ApiProperty(description: 'Prix le plus bas, en centimes d\'euro')]
        public ?int $lowestPriceCents,
        public array $categories,
        #[ApiProperty(description: 'Page de réservation')]
        public string $url,
    ) {
    }

    public static function fromEvent(Event $event, string $url): self
    {
        $categories = [];
        foreach ($event->getCategories() as $category) {
            $categories[] = new CategoryResource(
                $category->getName(),
                $category->getPriceCents(),
                $category->getAvailable(),
            );
        }

        return new self(
            $event->getSlug(),
            $event->getName(),
            $event->getVenue(),
            $event->getCity(),
            $event->getStartsAt(),
            $event->getDescription(),
            $event->isWaitingRoomEnabled(),
            $event->getRemainingSeats(),
            $event->getLowestPriceCents(),
            $categories,
            $url,
        );
    }
}
