<?php

declare(strict_types=1);

namespace App\DataFixtures;

use App\Entity\Event;
use Doctrine\Bundle\FixturesBundle\Fixture;
use Doctrine\Persistence\ObjectManager;

final class AppFixtures extends Fixture
{
    public function load(ObjectManager $manager): void
    {
        $concert = new Event(
            'nuit-electro-lyon',
            'Nuit Électro',
            'La Sucrière',
            'Lyon',
            new \DateTimeImmutable('+45 days 21:00'),
            "Le genre d'événement qui s'arrache en quelques minutes : c'est sur ce scénario que la plateforme est testée en charge.",
        );
        $concert->addCategory('Fosse', 4500, 4000);
        $concert->addCategory('Balcon', 6500, 900);
        $concert->addCategory('VIP', 15000, 100);
        $manager->persist($concert);

        $theatre = new Event('le-misanthrope-paris', 'Le Misanthrope', "Théâtre de l'Atelier", 'Paris', new \DateTimeImmutable('+20 days 20:30'));
        $theatre->addCategory('Orchestre', 4200, 250);
        $theatre->addCategory('Balcon', 2800, 150);
        $manager->persist($theatre);

        $talk = new Event('conf-php-bordeaux', 'Conférence PHP', 'Palais des Congrès', 'Bordeaux', new \DateTimeImmutable('+70 days 09:00'));
        $talk->addCategory('Early bird', 9900, 2);
        $talk->addCategory('Standard', 14900, 300);
        $manager->persist($talk);

        $manager->flush();
    }
}
