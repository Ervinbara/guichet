<?php

declare(strict_types=1);

namespace App\Command\Stress;

use App\Entity\Event;
use App\Entity\Order;
use App\Entity\TicketCategory;
use App\Ticketing\Checkout;
use App\Ticketing\Exception\SoldOutException;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\DependencyInjection\Attribute\When;

/**
 * Un acheteur pressé : lancé en N exemplaires simultanés par app:stress:flash-sale.
 * Affiche son bilan en JSON sur la dernière ligne.
 */
#[When('dev')]
#[When('test')]
#[AsCommand('app:stress:worker', 'Processus acheteur du test de vente flash (usage interne)', hidden: true)]
final readonly class StressWorkerCommand
{
    public function __construct(
        private EntityManagerInterface $em,
        private Checkout $checkout,
    ) {
    }

    public function __invoke(
        OutputInterface $output,
        #[Argument('Identifiant de la catégorie visée')] int $categoryId,
        #[Argument('Numéro du worker')] int $worker,
        #[Option('Tentatives d\'achat')] int $attempts = 50,
        #[Option('atomic (code réel) ou naive (lire puis écrire)')] string $strategy = 'atomic',
        #[Option('Instant de départ commun (timestamp, microsecondes)')] float $startAt = 0.0,
        #[Option('Latence simulée entre la décision et l\'écriture, en µs')] int $thinkTimeUs = 2000,
    ): int {
        $category = $this->em->find(TicketCategory::class, $categoryId) ?? throw new \InvalidArgumentException('Catégorie introuvable.');
        $eventId = (int) $category->getEvent()->getId();

        // Tous les workers démarrent au même instant, comme à l'ouverture d'une vente.
        $wait = $startAt - microtime(true);
        if ($wait > 0) {
            usleep((int) ($wait * 1_000_000));
        }

        $stats = ['ordered' => 0, 'tickets' => 0, 'sold_out' => 0, 'errors' => 0, 'error_sample' => null];
        $started = microtime(true);

        for ($i = 0; $i < $attempts; ++$i) {
            $quantity = random_int(1, 4);
            $email = \sprintf('w%d-%d@stress.test', $worker, $i);
            $this->em->clear();

            try {
                $ok = 'naive' === $strategy
                    ? $this->buyNaively($categoryId, $quantity, $email, $thinkTimeUs)
                    : $this->buyAtomically($eventId, $categoryId, $quantity, $email, $thinkTimeUs);
            } catch (\Throwable $e) {
                ++$stats['errors'];
                $stats['error_sample'] ??= $e::class.': '.$e->getMessage();
                if (!$this->em->isOpen()) {
                    break;
                }
                continue;
            }

            if ($ok) {
                ++$stats['ordered'];
                $stats['tickets'] += $quantity;
            } else {
                ++$stats['sold_out'];
            }
        }

        $stats['duration'] = microtime(true) - $started;
        $output->writeln(json_encode($stats, \JSON_THROW_ON_ERROR));

        return Command::SUCCESS;
    }

    /** Le vrai parcours de l'application. */
    private function buyAtomically(int $eventId, int $categoryId, int $quantity, string $email, int $thinkTimeUs): bool
    {
        $event = $this->em->find(Event::class, $eventId) ?? throw new \LogicException('Événement introuvable.');
        usleep($thinkTimeUs);

        try {
            $this->checkout->placeOrder($event, [$categoryId => $quantity], $email);
        } catch (SoldOutException) {
            return false;
        }

        return true;
    }

    /**
     * Ce qu'écrit un développeur pressé : lire le stock, vérifier en PHP, écrire le nouveau total.
     * C'est exactement ce que ferait un setter Doctrine suivi d'un flush(). Ne jamais faire ça.
     */
    private function buyNaively(int $categoryId, int $quantity, string $email, int $thinkTimeUs): bool
    {
        $category = $this->em->find(TicketCategory::class, $categoryId) ?? throw new \LogicException('Catégorie introuvable.');
        if ($category->getAvailable() < $quantity) {
            return false;
        }

        usleep($thinkTimeUs); // pendant ce temps, d'autres acheteurs lisent le même stock

        $this->em->getConnection()->executeStatement(
            'UPDATE ticket_category SET reserved = :reserved WHERE id = :id',
            ['reserved' => $category->getReserved() + $quantity, 'id' => $categoryId],
        );

        $now = new \DateTimeImmutable();
        $order = new Order($category->getEvent(), $email, $now, $now->modify('+30 minutes'));
        $order->addLine($category, $quantity);
        $this->em->persist($order);
        $this->em->flush();

        return true;
    }
}
