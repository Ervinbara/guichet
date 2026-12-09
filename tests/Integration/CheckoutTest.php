<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Entity\Event;
use App\Entity\TicketCategory;
use App\Tests\ResetsDatabase;
use App\Ticketing\Checkout;
use App\Ticketing\Exception\InvalidCartException;
use App\Ticketing\Exception\SoldOutException;
use App\Ticketing\PaymentConfirmation;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class CheckoutTest extends KernelTestCase
{
    use ResetsDatabase;

    private EntityManagerInterface $em;
    private Checkout $checkout;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->em = self::getContainer()->get(EntityManagerInterface::class);
        $this->checkout = self::getContainer()->get(Checkout::class);
        self::resetDatabase($this->em);
    }

    public function testPlacingAnOrderReservesSeats(): void
    {
        $event = self::createEvent($this->em);
        [$fosse, $vip] = $this->categories($event);

        $order = $this->checkout->placeOrder($event, [(int) $fosse->getId() => 3, (int) $vip->getId() => 1], 'a@example.com');

        self::assertSame(3 * 4500 + 15000, $order->getTotalCents());
        self::assertSame(3, $this->reservedInDatabase($fosse));
        self::assertSame(1, $this->reservedInDatabase($vip));
    }

    public function testLastSeatsCannotBeSoldTwice(): void
    {
        $event = self::createEvent($this->em, fosseQuota: 5);
        [$fosse] = $this->categories($event);

        $this->checkout->placeOrder($event, [(int) $fosse->getId() => 4], 'a@example.com');

        try {
            $this->checkout->placeOrder($event, [(int) $fosse->getId() => 2], 'b@example.com');
            self::fail('La commande aurait dû être refusée.');
        } catch (SoldOutException $e) {
            self::assertSame($fosse, $e->category);
        }

        $this->checkout->placeOrder($event, [(int) $fosse->getId() => 1], 'c@example.com');
        self::assertSame(5, $this->reservedInDatabase($fosse));
    }

    public function testFailedOrderReleasesEveryReservationOfTheCart(): void
    {
        $event = self::createEvent($this->em, fosseQuota: 100, vipQuota: 1);
        [$fosse, $vip] = $this->categories($event);

        try {
            // Les places Fosse sont réservées en premier, puis VIP échoue : tout doit être annulé.
            $this->checkout->placeOrder($event, [(int) $fosse->getId() => 2, (int) $vip->getId() => 2], 'a@example.com');
            self::fail('La commande aurait dû être refusée.');
        } catch (SoldOutException) {
        }

        self::assertSame(0, $this->reservedInDatabase($fosse));
        self::assertSame(0, $this->reservedInDatabase($vip));
    }

    public function testCartLimitsAreEnforced(): void
    {
        $event = self::createEvent($this->em);
        [$fosse] = $this->categories($event);

        $this->expectException(InvalidCartException::class);
        $this->checkout->placeOrder($event, [(int) $fosse->getId() => Checkout::MAX_TICKETS_PER_ORDER + 1], 'a@example.com');
    }

    public function testPaymentConfirmationIssuesTicketsOnce(): void
    {
        $event = self::createEvent($this->em);
        [$fosse] = $this->categories($event);
        $order = $this->checkout->placeOrder($event, [(int) $fosse->getId() => 2], 'a@example.com');
        $confirmation = self::getContainer()->get(PaymentConfirmation::class);

        self::assertTrue($confirmation->confirm($order, 'pi_1'));
        self::assertFalse($confirmation->confirm($order, 'pi_1'));

        self::assertSame(2, self::fetchInt($this->em, 'SELECT COUNT(*) FROM ticket'));
    }

    /** @return list<TicketCategory> */
    private function categories(Event $event): array
    {
        return [self::category($event, 'Fosse'), self::category($event, 'VIP')];
    }

    private function reservedInDatabase(TicketCategory $category): int
    {
        return self::fetchInt($this->em, 'SELECT reserved FROM ticket_category WHERE id = ?', $category->getId());
    }
}
