<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

/**
 * Une catégorie de places (fosse, balcon, VIP...) avec son quota.
 *
 * Le compteur `reserved` n'est jamais modifié via l'ORM : il est incrémenté par une
 * requête UPDATE conditionnelle et atomique (voir StockReservation), ce qui empêche
 * toute survente même quand des milliers de requêtes arrivent en même temps.
 */
#[ORM\Entity]
#[ORM\Table(name: 'ticket_category')]
class TicketCategory
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(options: ['default' => 0])]
    private int $reserved = 0;

    public function __construct(
        #[ORM\ManyToOne(inversedBy: 'categories')]
        #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        private Event $event,
        #[ORM\Column(length: 80)]
        private string $name,
        #[ORM\Column]
        private int $priceCents,
        #[ORM\Column]
        private int $quota,
    ) {
        if ($priceCents < 0 || $quota < 0) {
            throw new \InvalidArgumentException('Le prix et le quota doivent être positifs.');
        }
    }

    /**
     * Le nom et le prix se modifient librement : les commandes passées gardent le prix
     * figé sur leurs lignes. Le quota, lui, se modifie par CategoryQuota (requête atomique).
     */
    public function describe(string $name, int $priceCents): void
    {
        if ($priceCents < 0) {
            throw new \InvalidArgumentException('Le prix doit être positif.');
        }
        $this->name = $name;
        $this->priceCents = $priceCents;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getEvent(): Event
    {
        return $this->event;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function getPriceCents(): int
    {
        return $this->priceCents;
    }

    public function getQuota(): int
    {
        return $this->quota;
    }

    public function getReserved(): int
    {
        return $this->reserved;
    }

    public function getAvailable(): int
    {
        return max(0, $this->quota - $this->reserved);
    }

    public function isSoldOut(): bool
    {
        return 0 === $this->getAvailable();
    }
}
