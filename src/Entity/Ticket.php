<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Uid\Uuid;

#[ORM\Entity]
#[ORM\Table(name: 'ticket')]
class Ticket
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    /** Identifiant public du billet, encodé (et signé) dans le QR code. */
    #[ORM\Column(length: 36, unique: true)]
    private string $code;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $scannedAt = null;

    public function __construct(
        #[ORM\ManyToOne(inversedBy: 'tickets')]
        #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        private Order $order,
        #[ORM\ManyToOne]
        #[ORM\JoinColumn(nullable: false)]
        private TicketCategory $category,
        #[ORM\Column]
        private \DateTimeImmutable $issuedAt,
    ) {
        $this->code = Uuid::v7()->toRfc4122();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getOrder(): Order
    {
        return $this->order;
    }

    public function getCategory(): TicketCategory
    {
        return $this->category;
    }

    public function getCode(): string
    {
        return $this->code;
    }

    public function getIssuedAt(): \DateTimeImmutable
    {
        return $this->issuedAt;
    }

    public function getScannedAt(): ?\DateTimeImmutable
    {
        return $this->scannedAt;
    }
}
