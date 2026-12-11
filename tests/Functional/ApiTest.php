<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Tests\ResetsDatabase;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/** API publique en lecture seule. */
final class ApiTest extends WebTestCase
{
    use ResetsDatabase;

    public function testCatalogueListsUpcomingEventsWithAvailableSeats(): void
    {
        $client = self::createClient();
        $em = self::getContainer()->get(EntityManagerInterface::class);
        self::resetDatabase($em);
        self::createEvent($em, fosseQuota: 100, vipQuota: 10);

        $client->request('GET', '/api/events', server: ['HTTP_ACCEPT' => 'application/json']);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('public', (string) $client->getResponse()->headers->get('Cache-Control'));
        self::assertStringContainsString('s-maxage=2', (string) $client->getResponse()->headers->get('Cache-Control'));

        $events = json_decode((string) $client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($events);
        self::assertCount(1, $events);
        self::assertIsArray($events[0]);
        self::assertSame('concert-test', $events[0]['slug']);
        self::assertSame(110, $events[0]['remainingSeats']);
        self::assertSame(4500, $events[0]['lowestPriceCents']);
        self::assertArrayNotHasKey('organizer', $events[0], 'seules les données publiques sortent');
        self::assertIsString($events[0]['url']);
        self::assertStringEndsWith('/evenements/concert-test', $events[0]['url']);
    }

    public function testOneEventBySlugAndUnknownSlug(): void
    {
        $client = self::createClient();
        $em = self::getContainer()->get(EntityManagerInterface::class);
        self::resetDatabase($em);
        self::createEvent($em);

        $client->request('GET', '/api/events/concert-test', server: ['HTTP_ACCEPT' => 'application/ld+json']);
        self::assertResponseIsSuccessful();
        $event = json_decode((string) $client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($event);
        self::assertSame('/api/events/concert-test', $event['@id']);
        self::assertIsArray($event['categories']);
        self::assertCount(2, $event['categories']);

        $client->request('GET', '/api/events/inconnu', server: ['HTTP_ACCEPT' => 'application/json']);
        self::assertResponseStatusCodeSame(404);
    }
}
