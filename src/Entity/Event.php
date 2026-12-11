<?php

declare(strict_types=1);

namespace App\Entity;

use App\Repository\EventRepository;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity(repositoryClass: EventRepository::class)]
#[ORM\Index(name: 'idx_event_starts_at', columns: ['starts_at'])]
class Event
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    /** Forte affluence attendue : les acheteurs passent par la salle d'attente virtuelle. */
    #[ORM\Column(options: ['default' => false])]
    private bool $waitingRoomEnabled = false;

    /** Organisateur propriétaire. Nullable : les événements créés avant les comptes n'en ont pas. */
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(onDelete: 'SET NULL')]
    private ?Organizer $organizer = null;

    /** @var Collection<int, TicketCategory> */
    #[ORM\OneToMany(targetEntity: TicketCategory::class, mappedBy: 'event', cascade: ['persist'])]
    #[ORM\OrderBy(['priceCents' => 'DESC'])]
    private Collection $categories;

    public function __construct(
        #[ORM\Column(length: 120, unique: true)]
        private string $slug,
        #[ORM\Column(length: 180)]
        private string $name,
        #[ORM\Column(length: 180)]
        private string $venue,
        #[ORM\Column(length: 120)]
        private string $city,
        #[ORM\Column]
        private \DateTimeImmutable $startsAt,
        #[ORM\Column(type: Types::TEXT)]
        private string $description = '',
    ) {
        $this->categories = new ArrayCollection();
    }

    public function addCategory(string $name, int $priceCents, int $quota): TicketCategory
    {
        $category = new TicketCategory($this, $name, $priceCents, $quota);
        $this->categories->add($category);

        return $category;
    }

    public function enableWaitingRoom(): void
    {
        $this->waitingRoomEnabled = true;
    }

    public function setOrganizer(?Organizer $organizer): void
    {
        $this->organizer = $organizer;
    }

    public function getOrganizer(): ?Organizer
    {
        return $this->organizer;
    }

    /** Modification des informations publiques (le stock se modifie à part, voir CategoryQuota). */
    public function update(string $name, string $venue, string $city, \DateTimeImmutable $startsAt, string $description, bool $waitingRoom): void
    {
        $this->name = $name;
        $this->venue = $venue;
        $this->city = $city;
        $this->startsAt = $startsAt;
        $this->description = $description;
        $this->waitingRoomEnabled = $waitingRoom;
    }

    public function isWaitingRoomEnabled(): bool
    {
        return $this->waitingRoomEnabled;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getSlug(): string
    {
        return $this->slug;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function getVenue(): string
    {
        return $this->venue;
    }

    public function getCity(): string
    {
        return $this->city;
    }

    public function getStartsAt(): \DateTimeImmutable
    {
        return $this->startsAt;
    }

    public function getDescription(): string
    {
        return $this->description;
    }

    /** @return Collection<int, TicketCategory> */
    public function getCategories(): Collection
    {
        return $this->categories;
    }

    public function getRemainingSeats(): int
    {
        $remaining = 0;
        foreach ($this->categories as $category) {
            $remaining += $category->getAvailable();
        }

        return $remaining;
    }

    public function getCapacity(): int
    {
        $capacity = 0;
        foreach ($this->categories as $category) {
            $capacity += $category->getQuota();
        }

        return $capacity;
    }

    /** Moins de 10 % des places restantes : l'affiche le signale. */
    public function isSellingOut(): bool
    {
        $remaining = $this->getRemainingSeats();

        return $remaining > 0 && $remaining * 10 <= $this->getCapacity();
    }

    public function getLowestPriceCents(): ?int
    {
        $prices = $this->categories->map(static fn (TicketCategory $c): int => $c->getPriceCents())->toArray();

        return [] === $prices ? null : min($prices);
    }
}
