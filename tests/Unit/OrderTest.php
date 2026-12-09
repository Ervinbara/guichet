<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Entity\Event;
use App\Entity\Order;
use App\Entity\OrderStatus;
use App\Ticketing\TicketIssuer;
use PHPUnit\Framework\TestCase;

final class OrderTest extends TestCase
{
    public function testTotalIsComputedFromLinesWithFrozenPrices(): void
    {
        [$order] = $this->createOrder();

        self::assertSame(2 * 4500 + 15000, $order->getTotalCents());
        self::assertSame(3, $order->getTicketCount());
        self::assertMatchesRegularExpression('/^GCH-[2-9A-HJKMNP-Z]{8}$/', $order->getReference());
        self::assertSame(43, \strlen($order->getAccessToken()));
    }

    public function testMarkPaidIsIdempotent(): void
    {
        [$order] = $this->createOrder();
        $now = new \DateTimeImmutable();

        self::assertTrue($order->markPaid('pi_123', $now));
        self::assertFalse($order->markPaid('pi_123', $now), 'un webhook rejoué ne doit rien changer');
        self::assertSame(OrderStatus::Paid, $order->getStatus());
        self::assertSame('pi_123', $order->getPaymentReference());
    }

    public function testOnlyAPendingOrderPastItsDeadlineCanExpire(): void
    {
        [$order] = $this->createOrder();
        $deadline = $order->getExpiresAt();

        self::assertFalse($order->expire($deadline->modify('-1 second')));
        self::assertTrue($order->expire($deadline));
        self::assertSame(OrderStatus::Expired, $order->getStatus());
        self::assertFalse($order->expire($deadline), 'déjà expirée');

        $this->expectException(\DomainException::class);
        $order->markPaid('pi_1', $deadline);
    }

    public function testIssuerCreatesOneTicketPerSeatOnlyOnce(): void
    {
        [$order] = $this->createOrder();
        $issuer = new TicketIssuer();

        $issuer->issue($order, new \DateTimeImmutable());
        $issuer->issue($order, new \DateTimeImmutable());

        self::assertCount(3, $order->getTickets());
        $codes = $order->getTickets()->map(static fn ($t) => $t->getCode())->toArray();
        self::assertCount(3, array_unique($codes));
    }

    public function testCannotAddCategoryOfAnotherEvent(): void
    {
        [$order] = $this->createOrder();
        $other = new Event('autre', 'Autre', 'Salle', 'Paris', new \DateTimeImmutable('+1 day'));

        $this->expectException(\InvalidArgumentException::class);
        $order->addLine($other->addCategory('Fosse', 1000, 10), 1);
    }

    /** @return array{Order} */
    private function createOrder(): array
    {
        $event = new Event('e', 'Événement', 'Salle', 'Lyon', new \DateTimeImmutable('+1 month'));
        $fosse = $event->addCategory('Fosse', 4500, 100);
        $vip = $event->addCategory('VIP', 15000, 10);

        $now = new \DateTimeImmutable();
        $order = new Order($event, 'client@example.com', $now, $now->modify('+30 minutes'));
        $order->addLine($fosse, 2);
        $order->addLine($vip, 1);

        return [$order];
    }
}
