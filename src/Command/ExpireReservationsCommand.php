<?php

declare(strict_types=1);

namespace App\Command;

use App\Ticketing\ReservationExpirer;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

/** Même traitement que la tâche planifiée, lançable à la main ou depuis un cron. */
#[AsCommand('app:reservations:expire', 'Libère les places des commandes dont le délai de paiement est dépassé')]
final readonly class ExpireReservationsCommand
{
    public function __construct(private ReservationExpirer $expirer)
    {
    }

    public function __invoke(SymfonyStyle $io): int
    {
        $count = $this->expirer->expireDueOrders();
        $io->success(\sprintf('%d commande(s) expirée(s).', $count));

        return Command::SUCCESS;
    }
}
