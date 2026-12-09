<?php

declare(strict_types=1);

namespace App\Ticketing;

use App\Entity\Order;
use App\Entity\Ticket;

/** Crée un billet nominatif (code unique) par place achetée. */
final class TicketIssuer
{
    public function issue(Order $order, \DateTimeImmutable $now): void
    {
        if (!$order->getTickets()->isEmpty()) {
            return;
        }

        foreach ($order->getLines() as $line) {
            for ($i = 0; $i < $line->getQuantity(); ++$i) {
                $order->addTicket(new Ticket($order, $line->getCategory(), $now));
            }
        }
    }
}
