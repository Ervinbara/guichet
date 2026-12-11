<?php

declare(strict_types=1);

namespace App\Backoffice;

use App\Entity\Event;
use Symfony\Component\Validator\Constraints as Assert;

/** Saisie du formulaire d'événement, validée avant de toucher aux entités. */
final class EventDraft
{
    #[Assert\NotBlank(message: 'Donnez un nom à l\'événement.')]
    #[Assert\Length(max: 120)]
    public string $name = '';

    #[Assert\NotBlank(message: 'Indiquez la salle.')]
    #[Assert\Length(max: 120)]
    public string $venue = '';

    #[Assert\NotBlank(message: 'Indiquez la ville.')]
    #[Assert\Length(max: 80)]
    public string $city = '';

    #[Assert\NotNull(message: 'Indiquez la date et l\'heure.')]
    public ?\DateTimeImmutable $startsAt = null;

    #[Assert\Length(max: 2000)]
    public string $description = '';

    public bool $waitingRoom = false;

    /** @var list<CategoryDraft> */
    #[Assert\Valid]
    #[Assert\Count(min: 1, minMessage: 'Ajoutez au moins une catégorie de places.')]
    public array $categories = [];

    public static function fromEvent(Event $event): self
    {
        $draft = new self();
        $draft->name = $event->getName();
        $draft->venue = $event->getVenue();
        $draft->city = $event->getCity();
        $draft->startsAt = $event->getStartsAt();
        $draft->description = $event->getDescription();
        $draft->waitingRoom = $event->isWaitingRoomEnabled();
        foreach ($event->getCategories() as $category) {
            $draft->categories[] = CategoryDraft::fromCategory($category);
        }

        return $draft;
    }
}
