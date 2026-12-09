<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\Order;
use App\Entity\OrderStatus;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<Order> */
class OrderRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Order::class);
    }

    /**
     * Identifiants des commandes en attente dont le délai est dépassé, les plus anciennes d'abord.
     * Couvert par l'index (status, expires_at).
     *
     * @return list<int>
     */
    public function findIdsDueForExpiration(\DateTimeImmutable $now, int $limit): array
    {
        /** @var list<int> */
        return $this->createQueryBuilder('o')
            ->select('o.id')
            ->where('o.status = :pending')
            ->andWhere('o.expiresAt <= :now')
            ->setParameter('pending', OrderStatus::Pending)
            ->setParameter('now', $now)
            ->orderBy('o.expiresAt', 'ASC')
            ->setMaxResults($limit)
            ->getQuery()
            ->getSingleColumnResult();
    }

    public function findOneByAccessToken(string $token): ?Order
    {
        return $this->findOneBy(['accessToken' => $token]);
    }
}
