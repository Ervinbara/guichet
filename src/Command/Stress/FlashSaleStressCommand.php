<?php

declare(strict_types=1);

namespace App\Command\Stress;

use App\Entity\Event;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\DependencyInjection\Attribute\When;
use Symfony\Component\Process\Process;

/**
 * Simule l'ouverture d'une vente flash : N processus PHP indépendants (comme N requêtes
 * servies en parallèle par N workers PHP-FPM ou FrankenPHP) achètent en même temps des
 * places d'une même catégorie, puis on vérifie l'état de la base.
 *
 * Verdict attendu avec --strategy=atomic : 0 survente, compteur cohérent, 0 erreur.
 */
#[When('dev')]
#[When('test')]
#[AsCommand('app:stress:flash-sale', 'Test de concurrence : des acheteurs simultanés peuvent-ils provoquer une survente ?')]
final readonly class FlashSaleStressCommand
{
    private const string SLUG = 'stress-test';

    public function __construct(
        private EntityManagerInterface $em,
        #[Autowire('%kernel.project_dir%')]
        private string $projectDir,
        #[Autowire('%kernel.environment%')]
        private string $environment,
    ) {
    }

    public function __invoke(
        SymfonyStyle $io,
        #[Option('Nombre de processus acheteurs simultanés')] int $workers = 20,
        #[Option('Tentatives d\'achat par processus (1 à 4 places chacune)')] int $attempts = 50,
        #[Option('Places à vendre')] int $quota = 500,
        #[Option('atomic (code réel) ou naive (lire puis écrire, pour comparaison)')] string $strategy = 'atomic',
        #[Option('Latence simulée entre lecture et écriture, en µs')] int $thinkTimeUs = 2000,
    ): int {
        if (!\in_array($strategy, ['atomic', 'naive'], true)) {
            $io->error('--strategy doit valoir atomic ou naive.');

            return Command::INVALID;
        }

        $categoryId = $this->prepareEvent($quota);
        $platform = (new \ReflectionClass($this->em->getConnection()->getDatabasePlatform()))->getShortName();
        $demand = $workers * $attempts * 2.5;

        $io->title(\sprintf('Vente flash simulée · stratégie « %s »', $strategy));
        $io->listing([
            \sprintf('%d processus × %d tentatives, demande moyenne ≈ %d places pour %d disponibles', $workers, $attempts, $demand, $quota),
            \sprintf('Base de données : %s', $platform),
        ]);

        // Démarrage différé : on laisse à tous les processus le temps de booter avant le « top départ ».
        $startAt = microtime(true) + 2.0 + $workers * 0.15;
        $processes = [];
        for ($w = 1; $w <= $workers; ++$w) {
            $process = new Process([
                \PHP_BINARY, ...$this->phpIniArguments(), 'bin/console', 'app:stress:worker', (string) $categoryId, (string) $w,
                '--attempts='.$attempts, '--strategy='.$strategy, '--start-at='.\sprintf('%.6F', $startAt),
                '--think-time-us='.$thinkTimeUs, '--env='.$this->environment, '--no-debug',
            ], $this->projectDir, timeout: 600);
            $process->start();
            $processes[] = $process;
        }

        $totals = ['ordered' => 0, 'tickets' => 0, 'sold_out' => 0, 'errors' => 0];
        $errorSamples = [];
        $slowest = 0.0;
        foreach ($processes as $process) {
            $process->wait();
            $lines = preg_split('/\R/', trim($process->getOutput())) ?: [];
            /** @var array{ordered: int, tickets: int, sold_out: int, errors: int, error_sample: ?string, duration: float}|null $stats */
            $stats = json_decode((string) end($lines), true);
            if (!$process->isSuccessful() || !\is_array($stats)) {
                ++$totals['errors'];
                $errorSamples[] = 'Processus en échec : '.trim($process->getErrorOutput() ?: $process->getOutput());
                continue;
            }
            foreach (['ordered', 'tickets', 'sold_out', 'errors'] as $key) {
                $totals[$key] += $stats[$key];
            }
            if (null !== $stats['error_sample']) {
                $errorSamples[] = $stats['error_sample'];
            }
            $slowest = max($slowest, $stats['duration']);
        }

        $soldInDatabase = $this->fetchInt('SELECT COALESCE(SUM(quantity), 0) FROM order_line WHERE category_id = ?', $categoryId);
        $ordersInDatabase = $this->fetchInt('SELECT COUNT(DISTINCT order_id) FROM order_line WHERE category_id = ?', $categoryId);
        $counter = $this->fetchInt('SELECT reserved FROM ticket_category WHERE id = ?', $categoryId);
        $oversold = max(0, $soldInDatabase - $quota);
        $drift = $counter - $soldInDatabase;
        $attemptsTotal = $workers * $attempts;

        $io->table(['Mesure', 'Valeur'], [
            ['Tentatives d\'achat', $attemptsTotal],
            ['Commandes acceptées', $ordersInDatabase],
            ['Refus « complet »', $totals['sold_out']],
            ['Erreurs', $totals['errors']],
            ['Places vendues (lignes de commande)', $soldInDatabase.' / '.$quota],
            ['Compteur de stock en base', $counter],
            ['<options=bold>Places survendues</>', $oversold],
            ['<options=bold>Écart compteur / ventes réelles</>', $drift],
            ['Débit', \sprintf('%d tentatives/s', $slowest > 0 ? $attemptsTotal / $slowest : 0)],
        ]);

        foreach (array_slice(array_unique($errorSamples), 0, 3) as $sample) {
            $io->warning($sample);
        }

        $healthy = 0 === $oversold && 0 === $drift && 0 === $totals['errors'];
        if ($healthy) {
            $io->success('Aucune survente, compteur de stock exact.');
        } else {
            $io->error(\sprintf('%d place(s) survendue(s), écart de compteur de %d, %d erreur(s).', $oversold, $drift, $totals['errors']));
        }

        // En mode naïf, la survente est le résultat attendu de la démonstration.
        return $healthy || 'naive' === $strategy ? Command::SUCCESS : Command::FAILURE;
    }

    private function fetchInt(string $sql, int $categoryId): int
    {
        $value = $this->em->getConnection()->fetchOne($sql, [$categoryId]);

        return is_numeric($value) ? (int) $value : throw new \UnexpectedValueException('Résultat inattendu pour : '.$sql);
    }

    private function prepareEvent(int $quota): int
    {
        $connection = $this->em->getConnection();
        $eventId = $connection->fetchOne('SELECT id FROM event WHERE slug = ?', [self::SLUG]);
        if (false !== $eventId) {
            $orderIds = 'SELECT id FROM customer_order WHERE event_id = :e';
            $connection->executeStatement("DELETE FROM ticket WHERE order_id IN ($orderIds)", ['e' => $eventId]);
            $connection->executeStatement("DELETE FROM order_line WHERE order_id IN ($orderIds)", ['e' => $eventId]);
            $connection->executeStatement('DELETE FROM customer_order WHERE event_id = :e', ['e' => $eventId]);
            $connection->executeStatement('DELETE FROM ticket_category WHERE event_id = :e', ['e' => $eventId]);
            $connection->executeStatement('DELETE FROM event WHERE id = :e', ['e' => $eventId]);
        }

        $event = new Event(self::SLUG, 'Test de charge', 'Salle virtuelle', 'Nulle part', new \DateTimeImmutable('+1 year'));
        $category = $event->addCategory('Fosse', 4500, $quota);
        $this->em->persist($event);
        $this->em->flush();

        return (int) $category->getId();
    }

    /**
     * Les processus enfants doivent charger les mêmes extensions que le parent, même si elles
     * ont été activées en ligne de commande (php -d extension=...) plutôt que dans php.ini.
     *
     * @return list<string>
     */
    private function phpIniArguments(): array
    {
        $arguments = ['-d', 'display_startup_errors=0', '-d', 'log_errors=0'];
        foreach (['pdo_sqlite', 'pdo_pgsql', 'pdo_mysql'] as $extension) {
            if (\extension_loaded($extension)) {
                array_push($arguments, '-d', 'extension='.$extension);
            }
        }

        return $arguments;
    }
}
