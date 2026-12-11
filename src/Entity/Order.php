<?php

declare(strict_types=1);

namespace App\Entity;

use App\Repository\OrderRepository;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity(repositoryClass: OrderRepository::class)]
#[ORM\Table(name: 'customer_order')]
#[ORM\Index(name: 'idx_order_status_expires', columns: ['status', 'expires_at'])]
class Order
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    /** Référence lisible, communiquée au client (ex. GCH-7K3M9QX2). */
    #[ORM\Column(length: 16, unique: true)]
    private string $reference;

    /** Jeton secret et non devinable qui donne accès à la commande sans compte client. */
    #[ORM\Column(length: 64, unique: true)]
    private string $accessToken;

    #[ORM\Column(length: 16, enumType: OrderStatus::class)]
    private OrderStatus $status = OrderStatus::Pending;

    #[ORM\Column]
    private int $totalCents = 0;

    #[ORM\Column(length: 3)]
    private string $currency = 'EUR';

    #[ORM\Column(length: 255, nullable: true)]
    private ?string $paymentReference = null;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $paidAt = null;

    #[ORM\Column(length: 255, nullable: true)]
    private ?string $refundReference = null;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $refundedAt = null;

    /**
     * Dernier statut annoncé au client par e-mail. Un message rejoué par la file
     * (nouvel essai après une erreur) ne renvoie pas un e-mail déjà parti.
     */
    #[ORM\Column(length: 16, nullable: true, enumType: OrderStatus::class)]
    private ?OrderStatus $notifiedStatus = null;

    /** @var Collection<int, OrderLine> */
    #[ORM\OneToMany(targetEntity: OrderLine::class, mappedBy: 'order', cascade: ['persist'])]
    private Collection $lines;

    /** @var Collection<int, Ticket> */
    #[ORM\OneToMany(targetEntity: Ticket::class, mappedBy: 'order', cascade: ['persist'])]
    private Collection $tickets;

    public function __construct(
        #[ORM\ManyToOne]
        #[ORM\JoinColumn(nullable: false)]
        private Event $event,
        #[ORM\Column(length: 180)]
        private string $email,
        #[ORM\Column]
        private \DateTimeImmutable $createdAt,
        #[ORM\Column]
        private \DateTimeImmutable $expiresAt,
    ) {
        $this->reference = self::generateReference();
        $this->accessToken = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $this->lines = new ArrayCollection();
        $this->tickets = new ArrayCollection();
    }

    public function addLine(TicketCategory $category, int $quantity): OrderLine
    {
        if ($category->getEvent() !== $this->event) {
            throw new \InvalidArgumentException('Cette catégorie appartient à un autre événement.');
        }
        $line = new OrderLine($this, $category, $quantity);
        $this->lines->add($line);
        $this->totalCents += $line->getSubtotalCents();

        return $line;
    }

    /**
     * Passe la commande à « payée ». Idempotent : un second appel (webhook rejoué par
     * le prestataire de paiement, double clic...) ne fait rien et renvoie false.
     */
    public function markPaid(string $paymentReference, \DateTimeImmutable $now): bool
    {
        if (OrderStatus::Paid === $this->status) {
            return false;
        }
        if (OrderStatus::Pending !== $this->status) {
            throw new \DomainException(\sprintf('La commande %s est %s : elle ne peut plus être payée.', $this->reference, strtolower($this->status->label())));
        }

        $this->status = OrderStatus::Paid;
        $this->paymentReference = $paymentReference;
        $this->paidAt = $now;

        return true;
    }

    public function isDueForExpiration(\DateTimeImmutable $now): bool
    {
        return OrderStatus::Pending === $this->status && $now >= $this->expiresAt;
    }

    /**
     * Fin du délai de paiement : la commande expire, l'appelant doit rendre les places au stock.
     *
     * @return bool false si la commande n'est pas (ou plus) concernée : payée entre-temps, déjà expirée...
     */
    public function expire(\DateTimeImmutable $now): bool
    {
        if (!$this->isDueForExpiration($now)) {
            return false;
        }
        $this->status = OrderStatus::Expired;

        return true;
    }

    /**
     * Le paiement est arrivé après l'expiration, mais les places ont pu être réservées à nouveau :
     * la commande redevient payable.
     */
    public function reinstateAfterLatePayment(): void
    {
        if (OrderStatus::Expired !== $this->status) {
            throw new \DomainException(\sprintf('Seule une commande expirée peut être rétablie (%s).', $this->reference));
        }
        $this->status = OrderStatus::Pending;
    }

    /** Le paiement est arrivé trop tard et les places ont été revendues : l'acheteur doit être remboursé. */
    public function markRefundRequired(string $paymentReference): void
    {
        if (OrderStatus::Expired !== $this->status) {
            throw new \DomainException(\sprintf('Seule une commande expirée peut passer en remboursement (%s).', $this->reference));
        }
        $this->status = OrderStatus::RefundRequired;
        $this->paymentReference = $paymentReference;
    }

    /** Le prestataire a confirmé le remboursement d'un paiement arrivé trop tard. */
    public function markRefunded(string $refundReference, \DateTimeImmutable $now): void
    {
        if (OrderStatus::RefundRequired !== $this->status) {
            throw new \DomainException(\sprintf('Seule une commande à rembourser peut être remboursée (%s).', $this->reference));
        }
        $this->status = OrderStatus::Refunded;
        $this->refundReference = $refundReference;
        $this->refundedAt = $now;
    }

    /** Le statut actuel mérite-t-il un e-mail qui n'a pas encore été envoyé ? */
    public function needsCustomerNotification(): bool
    {
        return \in_array($this->status, [OrderStatus::Paid, OrderStatus::Refunded], true)
            && $this->notifiedStatus !== $this->status;
    }

    public function markCustomerNotified(): void
    {
        $this->notifiedStatus = $this->status;
    }

    public function addTicket(Ticket $ticket): void
    {
        $this->tickets->add($ticket);
    }

    public function getTicketCount(): int
    {
        $count = 0;
        foreach ($this->lines as $line) {
            $count += $line->getQuantity();
        }

        return $count;
    }

    private static function generateReference(): string
    {
        // Alphabet sans caractères ambigus (0/O, 1/I/L) : la référence est lue et dictée par des humains.
        $alphabet = '23456789ABCDEFGHJKMNPQRSTUVWXYZ';
        $reference = 'GCH-';
        for ($i = 0; $i < 8; ++$i) {
            $reference .= $alphabet[random_int(0, \strlen($alphabet) - 1)];
        }

        return $reference;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getEvent(): Event
    {
        return $this->event;
    }

    public function getEmail(): string
    {
        return $this->email;
    }

    public function getReference(): string
    {
        return $this->reference;
    }

    public function getAccessToken(): string
    {
        return $this->accessToken;
    }

    public function getStatus(): OrderStatus
    {
        return $this->status;
    }

    public function isPaid(): bool
    {
        return OrderStatus::Paid === $this->status;
    }

    public function getTotalCents(): int
    {
        return $this->totalCents;
    }

    public function getCurrency(): string
    {
        return $this->currency;
    }

    public function getPaymentReference(): ?string
    {
        return $this->paymentReference;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getExpiresAt(): \DateTimeImmutable
    {
        return $this->expiresAt;
    }

    public function getRefundReference(): ?string
    {
        return $this->refundReference;
    }

    public function getRefundedAt(): ?\DateTimeImmutable
    {
        return $this->refundedAt;
    }

    public function getPaidAt(): ?\DateTimeImmutable
    {
        return $this->paidAt;
    }

    /** @return Collection<int, OrderLine> */
    public function getLines(): Collection
    {
        return $this->lines;
    }

    /** @return Collection<int, Ticket> */
    public function getTickets(): Collection
    {
        return $this->tickets;
    }
}
