<?php

declare(strict_types=1);

namespace App\Message;

/** Rembourser un paiement arrivé après la revente des places. Traité en arrière-plan. */
final readonly class RefundOrder
{
    public function __construct(public int $orderId)
    {
    }
}
