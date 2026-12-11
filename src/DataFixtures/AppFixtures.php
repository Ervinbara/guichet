<?php

declare(strict_types=1);

namespace App\DataFixtures;

use App\Entity\Event;
use App\Entity\Organizer;
use Doctrine\Bundle\FixturesBundle\Fixture;
use Doctrine\Persistence\ObjectManager;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

final class AppFixtures extends Fixture
{
    /** Mot de passe des comptes de démonstration, affiché sur la page de connexion. */
    public const string DEMO_PASSWORD = 'guichet-demo';

    public function __construct(private readonly UserPasswordHasherInterface $hasher)
    {
    }

    public function load(ObjectManager $manager): void
    {
        $scene = $this->organizer($manager, 'scene@guichet.test', 'Scène Rhône Productions');
        $theatreCompany = $this->organizer($manager, 'theatre@guichet.test', "Compagnie de l'Atelier");
        $this->organizer($manager, 'admin@guichet.test', 'Équipe Guichet', ['ROLE_ADMIN']);

        $concert = new Event(
            'nuit-electro-lyon',
            'Nuit Électro',
            'La Sucrière',
            'Lyon',
            self::parisTime('+45 days 21:00'),
            "Huit heures de musique électronique sur deux scènes, jusqu'au lever du jour. 5 000 places, et la billetterie ouvre pour tout le monde à la même seconde : c'est sur ce scénario que la plateforme est testée en charge. La file d'attente garde l'ordre d'arrivée, même si vous actualisez la page.",
        );
        $concert->setOrganizer($scene);
        $concert->enableWaitingRoom();
        $concert->addCategory('Fosse', 4500, 4000);
        $concert->addCategory('Balcon', 6500, 900);
        $concert->addCategory('VIP', 15000, 100);
        $manager->persist($concert);

        $theatre = new Event(
            'le-misanthrope-paris',
            'Le Misanthrope',
            "Théâtre de l'Atelier",
            'Paris',
            self::parisTime('+20 days 20:30'),
            "Alceste ne supporte plus les compliments de salon et veut qu'on lui dise la vérité, même quand elle blesse. Une mise en scène sobre, cinq actes en alexandrins, 2\u{a0}h\u{a0}10 sans entracte.",
        );
        $theatre->setOrganizer($theatreCompany);
        $theatre->addCategory('Orchestre', 4200, 250);
        $theatre->addCategory('Balcon', 2800, 150);
        $manager->persist($theatre);

        $talk = new Event(
            'conf-php-bordeaux',
            'Conférence PHP',
            'Palais des Congrès',
            'Bordeaux',
            self::parisTime('+70 days 09:00'),
            "Une journée de retours d'expérience sur PHP en production : performances, files de messages, observabilité. Les deux places « Early bird » montrent l'affichage d'une catégorie presque épuisée.",
        );
        $talk->setOrganizer($scene);
        $talk->addCategory('Early bird', 9900, 2);
        $talk->addCategory('Standard', 14900, 300);
        $manager->persist($talk);

        $manager->flush();
    }

    /** @param list<string> $roles */
    private function organizer(ObjectManager $manager, string $email, string $name, array $roles = []): Organizer
    {
        $organizer = new Organizer($email, $name, $roles);
        $organizer->setPassword($this->hasher->hashPassword($organizer, self::DEMO_PASSWORD));
        $manager->persist($organizer);

        return $organizer;
    }

    /** Horaire saisi en heure de Paris, enregistré en UTC comme toutes les dates de la base. */
    private static function parisTime(string $time): \DateTimeImmutable
    {
        return (new \DateTimeImmutable($time, new \DateTimeZone('Europe/Paris')))->setTimezone(new \DateTimeZone('UTC'));
    }
}
