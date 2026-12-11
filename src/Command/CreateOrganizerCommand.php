<?php

declare(strict_types=1);

namespace App\Command;

use App\Entity\Organizer;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/** Crée un compte organisateur ; le mot de passe est demandé sans être affiché. */
#[AsCommand(name: 'app:organizer:create', description: 'Crée un compte organisateur')]
final readonly class CreateOrganizerCommand
{
    public function __construct(
        private EntityManagerInterface $em,
        private UserPasswordHasherInterface $hasher,
    ) {
    }

    public function __invoke(
        SymfonyStyle $io,
        #[Argument('Adresse e-mail de connexion')] string $email,
        #[Argument('Nom affiché')] string $name,
        #[Option('Accès à tous les événements')] bool $admin = false,
    ): int {
        $password = $io->askHidden('Mot de passe (12 caractères minimum)', static function (mixed $value): string {
            if (!\is_string($value) || mb_strlen($value) < 12) {
                throw new \RuntimeException('12 caractères minimum.');
            }

            return $value;
        });
        if (!\is_string($password)) {
            throw new \RuntimeException('Mot de passe manquant.');
        }

        $organizer = new Organizer($email, $name, $admin ? ['ROLE_ADMIN'] : []);
        $organizer->setPassword($this->hasher->hashPassword($organizer, $password));
        $this->em->persist($organizer);
        $this->em->flush();

        $io->success(\sprintf('Compte créé pour %s.', $organizer->getEmail()));

        return Command::SUCCESS;
    }
}
