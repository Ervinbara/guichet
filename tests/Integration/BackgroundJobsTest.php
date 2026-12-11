<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Entity\Order;
use App\Entity\OrderStatus;
use App\Message\NotifyCustomer;
use App\Message\PublishAvailability;
use App\Message\RefundOrder;
use App\MessageHandler\NotifyCustomerHandler;
use App\MessageHandler\PublishAvailabilityHandler;
use App\MessageHandler\RefundOrderHandler;
use App\Tests\ResetsDatabase;
use App\Ticketing\Checkout;
use App\Ticketing\PaymentConfirmation;
use App\Ticketing\ReservationExpirer;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Mercure\Jwt\StaticTokenProvider;
use Symfony\Component\Mercure\MockHub;
use Symfony\Component\Mercure\Update;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;
use Symfony\Component\Mime\Email;

/** Ce qui se passe après l'achat, en arrière-plan : e-mails, remboursements, places en direct. */
final class BackgroundJobsTest extends KernelTestCase
{
    use ResetsDatabase;

    private EntityManagerInterface $em;
    private Checkout $checkout;
    private PaymentConfirmation $confirmation;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->em = self::getContainer()->get(EntityManagerInterface::class);
        $this->checkout = self::getContainer()->get(Checkout::class);
        $this->confirmation = self::getContainer()->get(PaymentConfirmation::class);
        self::resetDatabase($this->em);
    }

    public function testPaymentQueuesOneEmailCarryingTheTickets(): void
    {
        $event = self::createEvent($this->em);
        $order = $this->checkout->placeOrder($event, [(int) self::category($event, 'Fosse')->getId() => 2], 'fan@example.com');

        $this->confirmation->confirm($order, 'pi_1');
        $this->confirmation->confirm($order, 'pi_1'); // webhook rejoué

        $queued = self::messages('async', NotifyCustomer::class);
        self::assertCount(1, $queued, 'un seul e-mail programmé, même si le paiement est confirmé deux fois');
        self::assertCount(0, self::getMailerMessages(), 'rien ne part pendant la requête de paiement');

        $handler = self::getContainer()->get(NotifyCustomerHandler::class);
        $handler($queued[0]);
        $handler($queued[0]); // message rejoué par la file après une erreur

        self::assertEmailCount(1);
        $email = self::getMailerMessage();
        self::assertInstanceOf(Email::class, $email);
        self::assertEmailAddressContains($email, 'To', 'fan@example.com');
        self::assertEmailSubjectContains($email, $order->getReference());
        self::assertEmailAttachmentCount($email, 1);
        self::assertSame('application/pdf', $email->getAttachments()[0]->getMediaType().'/'.$email->getAttachments()[0]->getMediaSubtype());
        self::assertEmailHtmlBodyContains($email, '/commande/'.$order->getAccessToken());
    }

    public function testPaymentArrivingAfterResaleIsRefundedAutomatically(): void
    {
        $event = self::createEvent($this->em, fosseQuota: 2);
        $fosse = (int) self::category($event, 'Fosse')->getId();
        $late = $this->checkout->placeOrder($event, [$fosse => 2], 'retard@example.com');

        $clock = self::getContainer()->get('clock');
        self::assertInstanceOf(MockClock::class, $clock);
        $clock->modify('+31 minutes');
        self::getContainer()->get(ReservationExpirer::class)->expireDueOrders();
        $event = $this->em->find($event::class, $event->getId());
        self::assertNotNull($event);
        $this->checkout->placeOrder($event, [$fosse => 2], 'rapide@example.com');

        $late = $this->reload($late);
        self::assertFalse($this->confirmation->confirm($late, 'pi_late'));
        $refunds = self::messages('async', RefundOrder::class);
        self::assertCount(1, $refunds);

        $refundHandler = self::getContainer()->get(RefundOrderHandler::class);
        $refundHandler($refunds[0]);
        $refundHandler($refunds[0]); // rejoué : pas de second remboursement

        $late = $this->reload($late);
        self::assertSame(OrderStatus::Refunded, $late->getStatus());
        self::assertSame('fake_refund_'.$late->getReference(), $late->getRefundReference());

        $notices = self::messages('async', NotifyCustomer::class);
        self::assertCount(1, $notices, 'un seul e-mail de remboursement');
        self::getContainer()->get(NotifyCustomerHandler::class)($notices[0]);
        self::assertEmailCount(1);
        $email = self::getMailerMessage();
        self::assertNotNull($email);
        self::assertEmailSubjectContains($email, 'Remboursement');
        self::assertEmailAttachmentCount($email, 0);
    }

    public function testABurstOfReservationsTriggersOneLiveUpdateWithFreshFigures(): void
    {
        $event = self::createEvent($this->em, fosseQuota: 50);
        $fosse = (int) self::category($event, 'Fosse')->getId();
        for ($i = 0; $i < 5; ++$i) {
            $this->checkout->placeOrder($event, [$fosse => 2], "fan{$i}@example.com");
        }

        $queued = self::messages('realtime', PublishAvailability::class);
        self::assertCount(1, $queued, '5 réservations en rafale : une seule diffusion en attente');

        $published = [];
        $hub = new MockHub('http://hub.test/.well-known/mercure', new StaticTokenProvider('token'), static function (Update $update) use (&$published): string {
            $published[] = $update;

            return 'id';
        });
        (new PublishAvailabilityHandler($this->em->getConnection(), $hub))($queued[0]);

        self::assertCount(1, $published);
        self::assertSame(['guichet/places/concert-test'], $published[0]->getTopics());
        self::assertFalse($published[0]->isPrivate());
        $data = json_decode($published[0]->getData(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($data);
        self::assertSame('concert-test', $data['slug']);
        self::assertSame(40 + 10, $data['remaining'], 'lues au moment de la diffusion : les 10 places réservées sont déduites');
        self::assertIsArray($data['categories']);
        self::assertSame(40, $data['categories'][(string) $fosse]);
    }

    /**
     * @template T of object
     *
     * @param class-string<T> $class
     *
     * @return list<T>
     */
    private static function messages(string $transport, string $class): array
    {
        $inMemory = self::getContainer()->get('messenger.transport.'.$transport);
        self::assertInstanceOf(InMemoryTransport::class, $inMemory);

        $messages = [];
        foreach ($inMemory->getSent() as $envelope) {
            $message = $envelope->getMessage();
            if ($message instanceof $class) {
                $messages[] = $message;
            }
        }

        return $messages;
    }

    private function reload(Order $order): Order
    {
        $this->em->clear();
        $fresh = $this->em->find(Order::class, $order->getId());
        self::assertNotNull($fresh);

        return $fresh;
    }
}
