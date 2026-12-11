<?php

declare(strict_types=1);

namespace App\Security;

use App\Entity\Event;
use App\Entity\Organizer;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\Voter\Vote;
use Symfony\Component\Security\Core\Authorization\Voter\Voter;

/**
 * Un organisateur ne gère que ses événements. Vérifié à chaque action, pas seulement
 * dans les listes : changer l'identifiant dans l'URL ne donne accès à rien.
 *
 * @extends Voter<string, Event>
 */
final class EventVoter extends Voter
{
    public const string MANAGE = 'EVENT_MANAGE';

    protected function supports(string $attribute, mixed $subject): bool
    {
        return self::MANAGE === $attribute && $subject instanceof Event;
    }

    protected function voteOnAttribute(string $attribute, mixed $subject, TokenInterface $token, ?Vote $vote = null): bool
    {
        $user = $token->getUser();
        if (!$user instanceof Organizer) {
            return false;
        }

        return $user->isAdmin() || $subject->getOrganizer()?->getId() === $user->getId();
    }
}
