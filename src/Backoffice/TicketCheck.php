<?php

declare(strict_types=1);

namespace App\Backoffice;

use App\Entity\Event;
use App\Ticketing\TicketSigner;
use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;

/**
 * Contrôle d'un billet à l'entrée.
 *
 * 1. La signature HMAC écarte les faux billets sans toucher à la base.
 * 2. Le billet est marqué utilisé par un UPDATE conditionnel (`scanned_at IS NULL`) :
 *    si deux portiques scannent le même QR code à la même milliseconde, un seul reçoit
 *    « valide ». Une capture d'écran partagée ne fait entrer qu'une personne.
 */
final readonly class TicketCheck
{
    public function __construct(
        private Connection $connection,
        private TicketSigner $signer,
        private ClockInterface $clock,
    ) {
    }

    public function check(string $payload, Event $event): ScanResult
    {
        $code = $this->signer->verify(trim($payload));
        if (null === $code) {
            return ScanResult::forged();
        }

        $now = $this->clock->now();
        $admitted = 1 === $this->connection->executeStatement(
            'UPDATE ticket SET scanned_at = :now
              WHERE code = :code AND scanned_at IS NULL
                AND category_id IN (SELECT id FROM ticket_category WHERE event_id = :event)',
            ['now' => $now->format('Y-m-d H:i:s'), 'code' => $code, 'event' => $event->getId()],
        );

        $ticket = $this->connection->fetchAssociative(
            'SELECT t.scanned_at, c.event_id, c.name
               FROM ticket t JOIN ticket_category c ON c.id = t.category_id
              WHERE t.code = :code',
            ['code' => $code],
        );
        if (false === $ticket) {
            return ScanResult::unknown();
        }
        if ((int) $event->getId() !== (is_numeric($ticket['event_id']) ? (int) $ticket['event_id'] : 0)) {
            return ScanResult::otherEvent();
        }

        $category = \is_string($ticket['name']) ? $ticket['name'] : '';
        if ($admitted) {
            return ScanResult::valid($category);
        }

        $scannedAt = \is_string($ticket['scanned_at']) ? new \DateTimeImmutable($ticket['scanned_at'], new \DateTimeZone('UTC')) : $now;

        return ScanResult::alreadyScanned($category, $scannedAt);
    }
}
