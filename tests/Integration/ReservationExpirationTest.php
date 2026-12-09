<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Entity\Order;
use App\Entity\OrderStatus;
use App\Tests\ResetsDatabase;
use App\Ticketing\Checkout;
use App\Ticketing\PaymentConfirmation;
use App\Ticketing\ReservationExpirer;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\MockClock;

final class ReservationExpirationTest extends KernelTestCase
{
    use ResetsDatabase;

    private EntityManagerInterface $em;
    private Checkout $checkout;
    private ReservationExpirer $expirer;
    private PaymentConfirmation $confirmation;
    private MockClock $clock;

    protected function setUp(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        $this->em = $container->get(EntityManagerInterface::class);
        $this->checkout = $container->get(Checkout::class);
        $this->expirer = $container->get(ReservationExpirer::class);
        $this->confirmation = $container->get(PaymentConfirmation::class);
        $clock = $container->get('clock');
        self::assertInstanceOf(MockClock::class, $clock);
        $this->clock = $clock;
        self::resetDatabase($this->em);
    }

    public function testUnpaidOrderExpiresAndReleasesItsSeats(): void
    {
        $event = self::createEvent($this->em);
        $fosse = self::category($event, 'Fosse');
        $order = $this->checkout->placeOrder($event, [(int) $fosse->getId() => 3], 'a@example.com');

        $this->clock->modify('+29 minutes');
        self::assertSame(0, $this->expirer->expireDueOrders(), 'encore dans le délai');

        $this->clock->modify('+1 minute');
        self::assertSame(1, $this->expirer->expireDueOrders());
        self::assertSame(0, $this->expirer->expireDueOrders(), 'une seconde exécution ne fait rien');

        self::assertSame(0, self::fetchInt($this->em, 'SELECT reserved FROM ticket_category WHERE id = ?', $fosse->getId()));
        self::assertSame(OrderStatus::Expired, $this->reload($order)->getStatus());
    }

    public function testPaidOrderNeverExpires(): void
    {
        $event = self::createEvent($this->em);
        $fosse = self::category($event, 'Fosse');
        $order = $this->checkout->placeOrder($event, [(int) $fosse->getId() => 2], 'a@example.com');
        $this->confirmation->confirm($order, 'pi_1');

        $this->clock->modify('+2 hours');

        self::assertSame(0, $this->expirer->expireDueOrders());
        self::assertSame(2, self::fetchInt($this->em, 'SELECT reserved FROM ticket_category WHERE id = ?', $fosse->getId()));
    }

    public function testExpirationWorksInBatches(): void
    {
        $event = self::createEvent($this->em, fosseQuota: 100);
        $fosse = self::category($event, 'Fosse');
        for ($i = 0; $i < 7; ++$i) {
            $this->checkout->placeOrder($event, [(int) $fosse->getId() => 1], "client{$i}@example.com");
        }

        $this->clock->modify('+31 minutes');

        self::assertSame(7, $this->expirer->expireDueOrders(batchSize: 3));
        self::assertSame(0, self::fetchInt($this->em, 'SELECT reserved FROM ticket_category WHERE id = ?', $fosse->getId()));
    }

    public function testLatePaymentTakesTheSeatsBackWhenStillAvailable(): void
    {
        $event = self::createEvent($this->em);
        $fosse = self::category($event, 'Fosse');
        $order = $this->checkout->placeOrder($event, [(int) $fosse->getId() => 2], 'a@example.com');
        $this->clock->modify('+31 minutes');
        $this->expirer->expireDueOrders();

        $order = $this->reload($order);
        self::assertTrue($this->confirmation->confirm($order, 'pi_late'));

        self::assertSame(OrderStatus::Paid, $order->getStatus());
        self::assertCount(2, $order->getTickets());
        self::assertSame(2, self::fetchInt($this->em, 'SELECT reserved FROM ticket_category WHERE id = ?', $fosse->getId()));
    }

    public function testLatePaymentIsFlaggedForRefundWhenSeatsWereResold(): void
    {
        $event = self::createEvent($this->em, fosseQuota: 2);
        $fosse = self::category($event, 'Fosse');
        $late = $this->checkout->placeOrder($event, [(int) $fosse->getId() => 2], 'retard@example.com');
        $this->clock->modify('+31 minutes');
        $this->expirer->expireDueOrders();

        // Les 2 places libérées sont achetées par quelqu'un d'autre...
        $event = $this->em->find($event::class, $event->getId());
        self::assertNotNull($event);
        $this->checkout->placeOrder($event, [(int) $fosse->getId() => 2], 'rapide@example.com');

        // ... puis le paiement du premier acheteur arrive enfin.
        $late = $this->reload($late);
        self::assertFalse($this->confirmation->confirm($late, 'pi_late'));

        self::assertSame(OrderStatus::RefundRequired, $late->getStatus());
        self::assertSame('pi_late', $late->getPaymentReference());
        self::assertCount(0, $late->getTickets());
        self::assertSame(2, self::fetchInt($this->em, 'SELECT reserved FROM ticket_category WHERE id = ?', $fosse->getId()), 'pas de survente');
    }

    private function reload(Order $order): Order
    {
        $this->em->clear();
        $reloaded = $this->em->find(Order::class, $order->getId());
        self::assertNotNull($reloaded);

        return $reloaded;
    }
}
