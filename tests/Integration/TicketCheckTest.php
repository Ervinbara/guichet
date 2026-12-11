<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Backoffice\ScanResult;
use App\Backoffice\TicketCheck;
use App\Entity\Event;
use App\Entity\Ticket;
use App\Tests\ResetsDatabase;
use App\Ticketing\Checkout;
use App\Ticketing\PaymentConfirmation;
use App\Ticketing\TicketSigner;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/** Contrôle à l'entrée : un billet n'entre qu'une fois, les faux sont rejetés. */
final class TicketCheckTest extends KernelTestCase
{
    use ResetsDatabase;

    private EntityManagerInterface $em;
    private TicketCheck $check;
    private TicketSigner $signer;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->em = self::getContainer()->get(EntityManagerInterface::class);
        $this->check = self::getContainer()->get(TicketCheck::class);
        $this->signer = self::getContainer()->get(TicketSigner::class);
        self::resetDatabase($this->em);
    }

    public function testATicketGetsInOnceOnly(): void
    {
        [$event, $ticket] = $this->paidTicket();
        $qr = $this->signer->sign($ticket->getCode());

        $first = $this->check->check($qr, $event);
        self::assertTrue($first->isValid());
        self::assertSame('Fosse', $first->category);

        $second = $this->check->check($qr, $event);
        self::assertSame(ScanResult::ALREADY_SCANNED, $second->status, 'la capture d\'écran du même billet est refusée');
        self::assertNotNull($second->scannedAt);
    }

    public function testForgedAndForeignTicketsAreRejected(): void
    {
        [$event, $ticket] = $this->paidTicket();
        $other = new Event('autre', 'Autre', 'Salle', 'Lyon', new \DateTimeImmutable('+5 days'));
        $other->addCategory('Unique', 1000, 10);
        $this->em->persist($other);
        $this->em->flush();

        $forged = 'GCH1.'.$ticket->getCode().'.AAAAAAAAAAAAAAAAAAAAAA';
        self::assertSame(ScanResult::FORGED, $this->check->check($forged, $event)->status);
        self::assertSame(ScanResult::FORGED, $this->check->check('n\'importe quoi', $event)->status);
        self::assertSame(ScanResult::UNKNOWN, $this->check->check($this->signer->sign('00000000-0000-7000-8000-000000000000'), $event)->status);

        self::assertSame(ScanResult::OTHER_EVENT, $this->check->check($this->signer->sign($ticket->getCode()), $other)->status);
        self::assertTrue($this->check->check($this->signer->sign($ticket->getCode()), $event)->isValid(), 'le refus à la mauvaise porte n\'a pas consommé le billet');
    }

    /** @return array{Event, Ticket} */
    private function paidTicket(): array
    {
        $event = self::createEvent($this->em);
        $order = self::getContainer()->get(Checkout::class)->placeOrder($event, [(int) self::category($event, 'Fosse')->getId() => 1], 'fan@example.com');
        self::getContainer()->get(PaymentConfirmation::class)->confirm($order, 'pi_test');
        $ticket = $order->getTickets()->first();
        self::assertInstanceOf(Ticket::class, $ticket);

        return [$event, $ticket];
    }
}
