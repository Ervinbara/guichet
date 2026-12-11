<?php

declare(strict_types=1);

namespace App\Backoffice;

use App\Entity\Event;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;

/**
 * Chiffres de vente lus directement en SQL : quelques agrégats suffisent, inutile de
 * charger des milliers de commandes dans l'ORM pour les compter.
 */
final readonly class SalesReport
{
    public function __construct(private Connection $connection)
    {
    }

    /**
     * Résumé par événement pour le tableau de bord.
     *
     * @param list<Event> $events
     *
     * @return array<int, array{quota: int, sold: int, revenue: int, scanned: int}> indexé par id d'événement
     */
    public function summaries(array $events): array
    {
        $ids = array_values(array_filter(array_map(static fn (Event $e): ?int => $e->getId(), $events)));
        if ([] === $ids) {
            return [];
        }

        $summaries = array_fill_keys($ids, ['quota' => 0, 'sold' => 0, 'revenue' => 0, 'scanned' => 0]);
        foreach ($this->connection->fetchAllAssociative(
            'SELECT event_id, SUM(quota) AS quota FROM ticket_category WHERE event_id IN (:ids) GROUP BY event_id',
            ['ids' => $ids], ['ids' => ArrayParameterType::INTEGER],
        ) as $row) {
            $id = self::int($row['event_id']);
            if (isset($summaries[$id])) {
                $summaries[$id]['quota'] = self::int($row['quota']);
            }
        }
        foreach ($this->connection->fetchAllAssociative(
            "SELECT o.event_id, SUM(l.quantity) AS sold, SUM(l.quantity * l.unit_price_cents) AS revenue
               FROM order_line l JOIN customer_order o ON o.id = l.order_id
              WHERE o.event_id IN (:ids) AND o.status = 'paid'
              GROUP BY o.event_id",
            ['ids' => $ids], ['ids' => ArrayParameterType::INTEGER],
        ) as $row) {
            $id = self::int($row['event_id']);
            if (isset($summaries[$id])) {
                $summaries[$id]['sold'] = self::int($row['sold']);
                $summaries[$id]['revenue'] = self::int($row['revenue']);
            }
        }
        foreach ($this->connection->fetchAllAssociative(
            'SELECT c.event_id, COUNT(t.id) AS scanned
               FROM ticket t JOIN ticket_category c ON c.id = t.category_id
              WHERE c.event_id IN (:ids) AND t.scanned_at IS NOT NULL
              GROUP BY c.event_id',
            ['ids' => $ids], ['ids' => ArrayParameterType::INTEGER],
        ) as $row) {
            $id = self::int($row['event_id']);
            if (isset($summaries[$id])) {
                $summaries[$id]['scanned'] = self::int($row['scanned']);
            }
        }

        return $summaries;
    }

    /**
     * Détail d'un événement : ventes par catégorie et commandes par statut.
     *
     * @return array{
     *     categories: list<array{id: int, name: string, price: int, quota: int, reserved: int, sold: int, revenue: int, scanned: int}>,
     *     statuses: array<string, int>,
     * }
     */
    public function forEvent(Event $event): array
    {
        $categories = [];
        foreach ($this->connection->fetchAllAssociative(
            "SELECT c.id, c.name, c.price_cents, c.quota, c.reserved,
                    COALESCE(s.sold, 0) AS sold, COALESCE(s.revenue, 0) AS revenue,
                    (SELECT COUNT(*) FROM ticket t WHERE t.category_id = c.id AND t.scanned_at IS NOT NULL) AS scanned
               FROM ticket_category c
               LEFT JOIN (
                    SELECT l.category_id, SUM(l.quantity) AS sold, SUM(l.quantity * l.unit_price_cents) AS revenue
                      FROM order_line l JOIN customer_order o ON o.id = l.order_id
                     WHERE o.event_id = :event AND o.status = 'paid'
                     GROUP BY l.category_id
               ) s ON s.category_id = c.id
              WHERE c.event_id = :event
              ORDER BY c.id",
            ['event' => $event->getId()],
        ) as $row) {
            $categories[] = [
                'id' => self::int($row['id']),
                'name' => \is_string($row['name']) ? $row['name'] : '',
                'price' => self::int($row['price_cents']),
                'quota' => self::int($row['quota']),
                'reserved' => self::int($row['reserved']),
                'sold' => self::int($row['sold']),
                'revenue' => self::int($row['revenue']),
                'scanned' => self::int($row['scanned']),
            ];
        }

        $statuses = [];
        foreach ($this->connection->fetchAllAssociative(
            'SELECT status, COUNT(*) AS n FROM customer_order WHERE event_id = :event GROUP BY status',
            ['event' => $event->getId()],
        ) as $row) {
            $statuses[\is_string($row['status']) ? $row['status'] : ''] = self::int($row['n']);
        }

        return ['categories' => $categories, 'statuses' => $statuses];
    }

    private static function int(mixed $value): int
    {
        return is_numeric($value) ? (int) $value : 0;
    }
}
