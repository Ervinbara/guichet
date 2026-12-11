<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\Event;
use App\Entity\Organizer;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<Event> */
class EventRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Event::class);
    }

    /** @return list<Event> */
    public function findUpcoming(\DateTimeImmutable $now): array
    {
        /** @var list<Event> */
        return $this->createQueryBuilder('e')
            ->addSelect('c')
            ->leftJoin('e.categories', 'c')
            ->where('e.startsAt > :now')
            ->setParameter('now', $now)
            ->orderBy('e.startsAt', 'ASC')
            ->getQuery()
            ->getResult();
    }

    public function findOneWithCategories(string $slug): ?Event
    {
        /** @var Event|null */
        return $this->createQueryBuilder('e')
            ->addSelect('c')
            ->leftJoin('e.categories', 'c')
            ->where('e.slug = :slug')
            ->setParameter('slug', $slug)
            ->getQuery()
            ->getOneOrNullResult();
    }

    /**
     * Événements gérés par un organisateur (tous pour un administrateur), du plus proche au plus lointain.
     *
     * @return list<Event>
     */
    public function findManagedBy(Organizer $organizer): array
    {
        $qb = $this->createQueryBuilder('e')->orderBy('e.startsAt', 'ASC');
        if (!$organizer->isAdmin()) {
            $qb->where('e.organizer = :organizer')->setParameter('organizer', $organizer);
        }

        /** @var list<Event> */
        return $qb->getQuery()->getResult();
    }
}
