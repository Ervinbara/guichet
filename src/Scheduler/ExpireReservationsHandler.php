<?php

declare(strict_types=1);

namespace App\Scheduler;

use App\Ticketing\ReservationExpirer;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
final readonly class ExpireReservationsHandler
{
    public function __construct(private ReservationExpirer $expirer)
    {
    }

    public function __invoke(ExpireReservations $message): void
    {
        $this->expirer->expireDueOrders();
    }
}
