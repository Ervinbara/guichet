<?php

declare(strict_types=1);

namespace App\Entity;

use App\Repository\OrganizerRepository;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Security\Core\User\PasswordAuthenticatedUserInterface;
use Symfony\Component\Security\Core\User\UserInterface;

/**
 * Compte du back-office. Un organisateur ne voit et ne contrôle que ses propres événements ;
 * un administrateur (ROLE_ADMIN) les voit tous.
 */
#[ORM\Entity(repositoryClass: OrganizerRepository::class)]
class Organizer implements UserInterface, PasswordAuthenticatedUserInterface
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 255)]
    private string $password = '';

    /** @param list<string> $roles */
    public function __construct(
        #[ORM\Column(length: 180, unique: true)]
        private string $email,
        #[ORM\Column(length: 120)]
        private string $name,
        #[ORM\Column(type: 'json')]
        private array $roles = [],
    ) {
        $this->email = mb_strtolower($email);
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getEmail(): string
    {
        return $this->email;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function getUserIdentifier(): string
    {
        return '' !== $this->email ? $this->email : throw new \LogicException('Organisateur sans e-mail.');
    }

    /** @return list<string> */
    public function getRoles(): array
    {
        return array_values(array_unique([...$this->roles, 'ROLE_ORGANIZER']));
    }

    public function isAdmin(): bool
    {
        return \in_array('ROLE_ADMIN', $this->roles, true);
    }

    public function getPassword(): string
    {
        return $this->password;
    }

    public function setPassword(string $hashedPassword): void
    {
        $this->password = $hashedPassword;
    }

    #[\Deprecated(message: 'Rien à effacer : aucun mot de passe en clair n\'est stocké.', since: '7.3')]
    public function eraseCredentials(): void
    {
    }

    /** La session ne stocke qu'une empreinte du mot de passe, jamais le hachage lui-même. */
    public function __serialize(): array
    {
        $data = (array) $this;
        $data["\0".self::class."\0password"] = hash('crc32c', $this->password);

        return $data;
    }
}
