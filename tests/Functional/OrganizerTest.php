<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Entity\Event;
use App\Entity\Organizer;
use App\Tests\ResetsDatabase;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/** Espace organisateur : connexion, cloisonnement entre organisateurs, gestion des événements. */
final class OrganizerTest extends WebTestCase
{
    use ResetsDatabase;

    private KernelBrowser $client;
    private EntityManagerInterface $em;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->em = self::getContainer()->get(EntityManagerInterface::class);
        self::resetDatabase($this->em);
    }

    public function testTheAreaRequiresAnAccountAndRejectsAWrongPassword(): void
    {
        $this->organizer('scene@example.com');

        $this->client->request('GET', '/organisateur');
        self::assertResponseRedirects('/organisateur/connexion');

        $this->client->followRedirect();
        $this->client->submitForm('Se connecter', ['email' => 'scene@example.com', 'password' => 'mauvais-mot-de-passe']);
        $this->client->followRedirect();
        self::assertSelectorExists('.note--error');

        $this->client->submitForm('Se connecter', ['email' => 'scene@example.com', 'password' => 'mot-de-passe-de-test']);
        self::assertResponseRedirects('/organisateur');
    }

    public function testAnOrganizerSeesAndManagesOnlyTheirOwnEvents(): void
    {
        $mine = self::createEvent($this->em);
        $theirs = new Event('autre-salle', 'Soirée concurrente', 'Autre salle', 'Paris', new \DateTimeImmutable('+10 days'));
        $theirs->addCategory('Unique', 2000, 50);
        $mine->setOrganizer($me = $this->organizer('scene@example.com'));
        $theirs->setOrganizer($this->organizer('autre@example.com'));
        $this->em->persist($theirs);
        $this->em->flush();

        $this->client->loginUser($me);
        $this->client->request('GET', '/organisateur');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.bo-table', 'Concert test');
        self::assertSelectorTextNotContains('.bo-table', 'Soirée concurrente');

        foreach (['', '/modifier', '/controle'] as $page) {
            $this->client->request('GET', '/organisateur/evenements/'.$theirs->getId().$page);
            self::assertResponseStatusCodeSame(403, 'changer l\'identifiant dans l\'URL ne donne accès à rien');
        }
        $this->client->request('POST', '/organisateur/evenements/'.$theirs->getId().'/controle', server: ['CONTENT_TYPE' => 'application/json'], content: '{"payload":"x"}');
        self::assertResponseStatusCodeSame(403);
    }

    public function testAnAdministratorSeesEveryEvent(): void
    {
        self::createEvent($this->em)->setOrganizer($this->organizer('scene@example.com'));
        $this->em->flush();

        $this->client->loginUser($this->organizer('admin@example.com', admin: true));
        $this->client->request('GET', '/organisateur');
        self::assertSelectorTextContains('.bo-table', 'Concert test');
    }

    public function testCreatingAnEventOpensItsPublicPage(): void
    {
        $this->client->loginUser($this->organizer('scene@example.com'));
        $crawler = $this->client->request('GET', '/organisateur/evenements/nouveau');

        $form = $crawler->selectButton('Créer et ouvrir la billetterie')->form();
        $this->client->submit($form, [
            'event_draft[name]' => 'Jazz à la cave',
            'event_draft[venue]' => 'Le Caveau',
            'event_draft[city]' => 'Lille',
            'event_draft[startsAt]' => (new \DateTimeImmutable('+40 days'))->format('Y-m-d\TH:i'),
            'event_draft[categories][0][name]' => 'Assis',
            'event_draft[categories][0][priceCents]' => '18,50',
            'event_draft[categories][0][quota]' => '80',
        ]);
        self::assertResponseRedirects();
        $this->client->followRedirect();
        self::assertSelectorTextContains('h1', 'Jazz à la cave');

        $this->client->request('GET', '/evenements/jazz-a-la-cave-lille');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.tariffs', '18,50');
    }

    public function testAnInvalidFormIsShownAgainWithErrors(): void
    {
        $this->client->loginUser($this->organizer('scene@example.com'));
        $crawler = $this->client->request('GET', '/organisateur/evenements/nouveau');
        $this->client->submit($crawler->selectButton('Créer et ouvrir la billetterie')->form(), ['event_draft[name]' => '']);

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('.bo-form', 'Donnez un nom');
    }

    public function testQuotaCannotDropBelowSeatsAlreadyTaken(): void
    {
        $event = self::createEvent($this->em, fosseQuota: 100);
        $event->setOrganizer($me = $this->organizer('scene@example.com'));
        $this->em->flush();
        $fosse = (int) self::category($event, 'Fosse')->getId();
        $this->em->getConnection()->executeStatement('UPDATE ticket_category SET reserved = 30 WHERE id = ?', [$fosse]);

        $this->client->loginUser($me);
        $crawler = $this->client->request('GET', '/organisateur/evenements/'.$event->getId().'/modifier');
        $this->client->submit($crawler->selectButton('Enregistrer')->form(), [
            'event_draft[categories][0][quota]' => '20',
            'event_draft[categories][1][quota]' => '25',
        ]);
        $this->client->followRedirect();

        self::assertSelectorTextContains('.note--warn', 'Fosse');
        self::assertSame(100, self::fetchInt($this->em, 'SELECT quota FROM ticket_category WHERE id = ?', $fosse), 'refusé : 30 places déjà prises');
        self::assertSame(25, self::fetchInt($this->em, 'SELECT quota FROM ticket_category WHERE id = ?', (int) self::category($event, 'VIP')->getId()));
    }

    public function testPublicPagesStayCacheableForALoggedInOrganizer(): void
    {
        self::createEvent($this->em);
        $this->client->loginUser($this->organizer('scene@example.com'));

        $this->client->request('GET', '/comment-ca-marche');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('public', (string) $this->client->getResponse()->headers->get('Cache-Control'));
        self::assertFalse($this->client->getResponse()->headers->has('Set-Cookie'));
    }

    private function organizer(string $email, bool $admin = false): Organizer
    {
        $organizer = new Organizer($email, 'Organisateur '.$email, $admin ? ['ROLE_ADMIN'] : []);
        $hasher = self::getContainer()->get(UserPasswordHasherInterface::class);
        $organizer->setPassword($hasher->hashPassword($organizer, 'mot-de-passe-de-test'));
        $this->em->persist($organizer);
        $this->em->flush();

        return $organizer;
    }
}
