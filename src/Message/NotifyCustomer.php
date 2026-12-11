<?php

declare(strict_types=1);

namespace App\Message;

/**
 * Prévenir l'acheteur du nouveau statut de sa commande : billets en pièce jointe après
 * le paiement, confirmation après un remboursement. Traité en arrière-plan.
 */
final readonly class NotifyCustomer
{
    public function __construct(public int $orderId)
    {
    }
}
