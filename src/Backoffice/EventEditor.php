<?php

declare(strict_types=1);

namespace App\Backoffice;

use App\Entity\Event;
use App\Entity\Organizer;
use App\Entity\TicketCategory;
use App\Repository\EventRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\String\Slugger\SluggerInterface;

/** Crée et modifie les événements d'un organisateur à partir du formulaire. */
final readonly class EventEditor
{
    public function __construct(
        private EntityManagerInterface $em,
        private EventRepository $events,
        private SluggerInterface $slugger,
        private CategoryQuota $quotas,
    ) {
    }

    public function create(EventDraft $draft, Organizer $organizer): Event
    {
        \assert(null !== $draft->startsAt);
        $event = new Event($this->uniqueSlug($draft->name.' '.$draft->city), $draft->name, $draft->venue, $draft->city, $draft->startsAt, $draft->description);
        $event->setOrganizer($organizer);
        if ($draft->waitingRoom) {
            $event->enableWaitingRoom();
        }
        foreach ($draft->categories as $category) {
            $event->addCategory($category->name, (int) $category->priceCents, (int) $category->quota);
        }
        $this->em->persist($event);
        $this->em->flush();

        return $event;
    }

    /**
     * @return list<string> les catégories dont le quota n'a pas pu baisser (places déjà prises)
     */
    public function update(Event $event, EventDraft $draft): array
    {
        \assert(null !== $draft->startsAt);
        $event->update($draft->name, $draft->venue, $draft->city, $draft->startsAt, $draft->description, $draft->waitingRoom);

        /** @var array<int, TicketCategory> $existing */
        $existing = [];
        foreach ($event->getCategories() as $category) {
            $existing[(int) $category->getId()] = $category;
        }

        $quotaChanges = [];
        foreach ($draft->categories as $line) {
            // Seules les catégories de *cet* événement sont modifiables, quel que soit l'id envoyé.
            $category = null !== $line->id ? ($existing[$line->id] ?? null) : null;
            if (null === $category) {
                $event->addCategory($line->name, (int) $line->priceCents, (int) $line->quota);
                continue;
            }
            $category->describe($line->name, (int) $line->priceCents);
            $quotaChanges[] = [$category, (int) $line->quota];
        }
        $this->em->flush();

        $refused = [];
        foreach ($quotaChanges as [$category, $quota]) {
            if (!$this->quotas->change($category, $quota)) {
                $refused[] = $category->getName();
            }
        }

        return $refused;
    }

    private function uniqueSlug(string $text): string
    {
        $base = $this->slugger->slug($text)->lower()->truncate(60, '', false)->trim('-')->toString();
        $base = '' !== $base ? $base : 'evenement';
        $slug = $base;
        for ($i = 2; null !== $this->events->findOneBy(['slug' => $slug]); ++$i) {
            $slug = $base.'-'.$i;
        }

        return $slug;
    }
}
