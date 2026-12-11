<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Entity\Order;
use App\Tests\ResetsDatabase;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\MockClock;

/** Parcours complet d'un acheteur, du catalogue au PDF des billets. */
final class PurchaseFlowTest extends WebTestCase
{
    use ResetsDatabase;

    public function testBuyerCanBuyAndDownloadTickets(): void
    {
        $client = self::createClient();
        $em = self::getContainer()->get(EntityManagerInterface::class);
        self::resetDatabase($em);
        $event = self::createEvent($em);
        $fosse = self::category($event, 'Fosse');

        $client->request('GET', '/');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.event-card', 'Concert test');

        $client->clickLink('Concert test');
        self::assertResponseIsSuccessful();
        $crawler = $client->clickLink('Réserver');
        self::assertResponseIsSuccessful();

        $form = $crawler->selectButton('Continuer vers le paiement')->form();
        $form['form[qty_'.$fosse->getId().']'] = '2';
        $form['form[email]'] = 'acheteur@example.com';
        $client->submit($form);

        self::assertResponseRedirects();
        $crawler = $client->followRedirect();
        self::assertSelectorTextContains('h1', 'Paiement simulé');
        self::assertSelectorTextContains('.total', '90,00');

        $client->submit($crawler->selectButton('Payer')->form());
        $client->followRedirect();
        self::assertSelectorTextContains('.badge', 'Payée');

        $client->clickLink('Télécharger les billets (PDF)');
        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('Content-Type', 'application/pdf');
        self::assertStringStartsWith('%PDF-', (string) $client->getResponse()->getContent());

        $order = $em->getRepository(Order::class)->findOneBy(['email' => 'acheteur@example.com']);
        self::assertNotNull($order);
        self::assertCount(2, $order->getTickets());
    }

    public function testSoldOutCategoryIsReported(): void
    {
        $client = self::createClient();
        $em = self::getContainer()->get(EntityManagerInterface::class);
        self::resetDatabase($em);
        $event = self::createEvent($em, fosseQuota: 2);
        $fosse = self::category($event, 'Fosse');

        $crawler = $client->request('GET', '/evenements/concert-test/reserver');
        $form = $crawler->selectButton('Continuer vers le paiement')->form();

        // Quelqu'un achète les 2 dernières places pendant que notre acheteur remplit le formulaire.
        $em->getConnection()->executeStatement('UPDATE ticket_category SET reserved = quota WHERE id = ?', [$fosse->getId()]);

        $form['form[qty_'.$fosse->getId().']'] = '2';
        $form['form[email]'] = 'tard@example.com';
        $client->submit($form);

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('form', 'Plus assez de places « Fosse »');
    }

    public function testPaymentPageIsClosedOnceTheReservationHasExpired(): void
    {
        $client = self::createClient();
        // Même conteneur (donc même horloge simulée) pour toutes les requêtes du test.
        $client->disableReboot();
        $em = self::getContainer()->get(EntityManagerInterface::class);
        self::resetDatabase($em);
        $event = self::createEvent($em);

        $crawler = $client->request('GET', '/evenements/concert-test/reserver');
        $form = $crawler->selectButton('Continuer vers le paiement')->form();
        $form['form[qty_'.self::category($event, 'Fosse')->getId().']'] = '1';
        $form['form[email]'] = 'lent@example.com';
        $client->submit($form);
        $paymentUrl = (string) $client->getResponse()->headers->get('Location');

        $clock = self::getContainer()->get('clock');
        self::assertInstanceOf(MockClock::class, $clock);
        $clock->modify('+31 minutes');

        $client->request('GET', $paymentUrl);
        self::assertResponseStatusCodeSame(404);
    }

    public function testUnknownOrderTokenGives404(): void
    {
        $client = self::createClient();
        $client->request('GET', '/commande/'.str_repeat('a', 43));

        self::assertResponseStatusCodeSame(404);
    }

    /** Régression : un jeton lié à la session ferait échouer tous les achats de la vente flash. */
    public function testBookingFormUsesASessionlessCsrfToken(): void
    {
        $client = self::createClient();
        $em = self::getContainer()->get(EntityManagerInterface::class);
        self::resetDatabase($em);
        $event = self::createEvent($em);

        $crawler = $client->request('GET', '/evenements/concert-test/reserver');
        self::assertSame('csrf-token', $crawler->filter('input[name="form[_token]"]')->attr('value'));

        $client->request('POST', '/evenements/concert-test/reserver', [
            'form' => ['qty_'.self::category($event, 'Fosse')->getId() => '1', 'qty_'.self::category($event, 'VIP')->getId() => '0', 'email' => 'sans-session@example.com', '_token' => 'csrf-token'],
        ], server: ['HTTP_ORIGIN' => 'http://localhost']);
        self::assertResponseRedirects();
    }
}
