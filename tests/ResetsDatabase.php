<?php

declare(strict_types=1);

namespace App\Tests;

use App\Entity\Event;
use App\Entity\TicketCategory;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Psr\Cache\CacheItemPoolInterface;

/** Recrée un état vierge avant chaque test : les tests restent indépendants les uns des autres. */
trait ResetsDatabase
{
    protected static function resetDatabase(EntityManagerInterface $em): void
    {
        $metadata = $em->getMetadataFactory()->getAllMetadata();
        $tool = new SchemaTool($em);
        $tool->dropSchema($metadata);
        $tool->createSchema($metadata);

        // Les compteurs de limitation de débit survivent aux requêtes : on repart aussi de zéro.
        $counters = self::getContainer()->get('cache.rate_limiter');
        self::assertInstanceOf(CacheItemPoolInterface::class, $counters);
        $counters->clear();
    }

    protected static function createEvent(EntityManagerInterface $em, int $fosseQuota = 100, int $vipQuota = 10): Event
    {
        $event = new Event('concert-test', 'Concert test', 'Salle test', 'Lyon', new \DateTimeImmutable('+30 days'));
        $event->addCategory('Fosse', 4500, $fosseQuota);
        $event->addCategory('VIP', 15000, $vipQuota);
        $em->persist($event);
        $em->flush();

        return $event;
    }

    protected static function category(Event $event, string $name): TicketCategory
    {
        foreach ($event->getCategories() as $category) {
            if ($name === $category->getName()) {
                return $category;
            }
        }

        throw new \LogicException(\sprintf('Catégorie « %s » introuvable.', $name));
    }

    protected static function fetchInt(EntityManagerInterface $em, string $sql, mixed ...$params): int
    {
        $value = $em->getConnection()->fetchOne($sql, $params);
        if (!is_numeric($value)) {
            throw new \LogicException(\sprintf('Résultat non numérique pour : %s', $sql));
        }

        return (int) $value;
    }
}
