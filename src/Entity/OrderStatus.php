<?php

declare(strict_types=1);

namespace App\Entity;

enum OrderStatus: string
{
    /** Places réservées, paiement en attente. */
    case Pending = 'pending';
    case Paid = 'paid';
    /** Délai de paiement dépassé, places rendues au stock. */
    case Expired = 'expired';
    case Cancelled = 'cancelled';
    /** Paiement reçu après l'expiration, alors que les places ont été revendues : à rembourser. */
    case RefundRequired = 'refund_required';
    /** Paiement tardif remboursé par le prestataire. */
    case Refunded = 'refunded';

    public function label(): string
    {
        return match ($this) {
            self::Pending => 'En attente de paiement',
            self::Paid => 'Payée',
            self::Expired => 'Expirée',
            self::Cancelled => 'Annulée',
            self::RefundRequired => 'Remboursement en cours',
            self::Refunded => 'Remboursée',
        };
    }
}
