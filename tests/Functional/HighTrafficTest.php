<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Entity\Event;
use App\Tests\RequiresRedis;
use App\Tests\ResetsDatabase;
use App\WaitingRoom\WaitingRoom;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/** Protections des pics de trafic : cache partagé, salle d'attente, limitation de débit. */
final class HighTrafficTest extends WebTestCase
{
    use RequiresRedis;
    use ResetsDatabase;

    public function testPublicPagesAreCacheableAndCarryNoPersonalData(): void
    {
        [$client] = $this->start();

        foreach (['/', '/evenements/concert-test'] as $url) {
            $client->request('GET', $url);
            self::assertResponseIsSuccessful();
            self::assertResponseHeaderSame('Cache-Control', 'max-age=0, public, s-maxage=2, stale-while-revalidate=10');
            self::assertFalse($client->getResponse()->headers->has('Set-Cookie'), 'une réponse partagée ne pose jamais de cookie');
        }

        $client->request('GET', '/evenements/concert-test/reserver');
        self::assertStringContainsString('no-store', (string) $client->getResponse()->headers->get('Cache-Control'));
    }

    public function testTheBookingPageCannotBeReachedWithoutQueueing(): void
    {
        [$client] = $this->start(waitingRoom: true);
        self::flushWaitingRooms(self::getContainer());

        $client->request('GET', '/evenements/concert-test/reserver');
        self::assertResponseRedirects('/evenements/concert-test/file-attente', 303);
        $client->request('POST', '/evenements/concert-test/reserver');
        self::assertResponseRedirects('/evenements/concert-test/file-attente', 303);
    }

    public function testAVisitorWaitsThenBooksAndFreesHisSlot(): void
    {
        [$client, $event] = $this->start(waitingRoom: true);
        self::flushWaitingRooms(self::getContainer());
        $room = self::getContainer()->get(WaitingRoom::class);
        $room->enter('concert-test', 'premier');
        $room->enter('concert-test', 'deuxieme');

        $client->request('GET', '/evenements/concert-test');
        $client->clickLink('Réserver');
        self::assertSelectorTextContains('[data-position]', '1');
        $client->request('GET', '/evenements/concert-test/file-attente/etat');
        self::assertJsonStringEqualsJsonString('{"state":"waiting","position":1,"retry_after":2}', (string) $client->getResponse()->getContent());

        $room->leave('concert-test', 'premier');
        $client->request('GET', '/evenements/concert-test/file-attente/etat');
        self::assertStringContainsString('admitted', (string) $client->getResponse()->getContent());

        $crawler = $client->request('GET', '/evenements/concert-test/reserver');
        $form = $crawler->selectButton('Continuer vers le paiement')->form();
        $form['form[qty_'.self::category($event, 'Fosse')->getId().']'] = '1';
        $form['form[email]'] = 'patient@example.com';
        $client->submit($form);
        self::assertStringContainsString('/paiement-simule/', (string) $client->getResponse()->headers->get('Location'));

        self::assertTrue($room->enter('concert-test', 'suivant')->isAdmitted(), 'le créneau est libéré dès la commande passée');
    }

    public function testSoldOutEventTellsTheQueue(): void
    {
        [$client, , $em] = $this->start(waitingRoom: true);
        self::flushWaitingRooms(self::getContainer());
        $em->getConnection()->executeStatement('UPDATE ticket_category SET reserved = quota');

        $client->followRedirects();
        $client->request('GET', '/evenements/concert-test/file-attente');

        self::assertSelectorTextContains('.waiting-room [data-state=sold_out]:not([hidden])', 'Complet pour le moment');
    }

    public function testCheckoutIsRateLimitedPerAddressAndTheAddressCannotBeFaked(): void
    {
        [$client] = $this->start();

        for ($i = 0; $i < 10; ++$i) {
            // Sans proxy de confiance, X-Forwarded-For doit être ignoré : sinon un robot changerait d'adresse à volonté.
            $client->request('POST', '/evenements/concert-test/reserver', server: ['HTTP_X_FORWARDED_FOR' => '203.0.113.'.$i]);
            self::assertResponseStatusCodeSame(200);
        }
        $client->request('POST', '/evenements/concert-test/reserver', server: ['HTTP_X_FORWARDED_FOR' => '203.0.113.99']);
        self::assertResponseStatusCodeSame(429);
        self::assertGreaterThan(0, (int) $client->getResponse()->headers->get('Retry-After'));

        $client->request('POST', '/evenements/concert-test/reserver', server: ['REMOTE_ADDR' => '198.51.100.7']);
        self::assertResponseStatusCodeSame(200, 'les autres adresses ne sont pas touchées');
    }

    /** @return array{KernelBrowser, Event, EntityManagerInterface} */
    private function start(bool $waitingRoom = false): array
    {
        $client = self::createClient();
        // Même conteneur (compteurs en mémoire, horloge simulée) pour toutes les requêtes du test.
        $client->disableReboot();
        $em = self::getContainer()->get(EntityManagerInterface::class);
        self::resetDatabase($em);
        $event = self::createEvent($em);
        if ($waitingRoom) {
            $event->enableWaitingRoom();
            $em->flush();
        }

        return [$client, $event, $em];
    }
}
