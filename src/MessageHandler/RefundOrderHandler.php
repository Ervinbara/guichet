<?php

declare(strict_types=1);

namespace App\MessageHandler;

use App\Entity\Order;
use App\Entity\OrderStatus;
use App\Message\NotifyCustomer;
use App\Message\RefundOrder;
use App\Payment\PaymentGateway;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Rembourse un paiement arrivé trop tard (places revendues entre-temps).
 *
 * La commande est verrouillée pendant l'appel au prestataire : deux exécutions concurrentes
 * du même message ne remboursent pas deux fois. Si le processus tombe après le remboursement
 * mais avant l'enregistrement, le nouvel essai réutilise la même clé d'idempotence chez le
 * prestataire, qui renvoie le remboursement déjà fait.
 */
#[AsMessageHandler]
final readonly class RefundOrderHandler
{
    public function __construct(
        private EntityManagerInterface $em,
        private PaymentGateway $paymentGateway,
        private MessageBusInterface $bus,
        private ClockInterface $clock,
        private LoggerInterface $logger,
    ) {
    }

    public function __invoke(RefundOrder $message): void
    {
        $this->em->wrapInTransaction(function () use ($message): void {
            $order = $this->em->find(Order::class, $message->orderId, LockMode::PESSIMISTIC_WRITE);
            if (null === $order || OrderStatus::RefundRequired !== $order->getStatus()) {
                return;
            }

            $order->markRefunded($this->paymentGateway->refund($order), $this->clock->now());
            // Même transaction que le changement de statut : l'e-mail part si, et seulement si, le remboursement est enregistré.
            $this->bus->dispatch(new NotifyCustomer($message->orderId));

            $this->logger->notice('Commande {reference} remboursée ({refund}).', [
                'reference' => $order->getReference(),
                'refund' => $order->getRefundReference(),
            ]);
        });
    }
}
