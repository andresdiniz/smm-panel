<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\Order;
use App\Entity\Payment;
use App\Entity\Wallet;
use App\Entity\WalletTransaction;
use App\Enum\TransactionType;
use App\Message\ProcessOrderMessage;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Messenger\MessageBusInterface;

/** Converte, uma unica vez, um checkout de visitante pago em pedido real. */
final class GuestCheckoutFulfillmentService
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly MessageBusInterface $bus,
    ) {}

    public function fulfillApprovedPayment(Payment $payment): void
    {
        if ($payment->getGuestCheckout() === null) {
            return;
        }

        $orderId = $this->em->wrapInTransaction(function () use ($payment): ?int {
            $this->em->refresh($payment, LockMode::PESSIMISTIC_WRITE);
            if ($payment->getStatus() !== Payment::STATUS_APPROVED) {
                return null;
            }

            $checkout = $payment->getGuestCheckout();
            if ($checkout === null) {
                return null;
            }
            $this->em->refresh($checkout, LockMode::PESSIMISTIC_WRITE);
            if ($checkout->getOrder() !== null) {
                return null;
            }

            $wallet = $this->em->createQueryBuilder()
                ->select('w')
                ->from(Wallet::class, 'w')
                ->where('w.user = :user')
                ->setParameter('user', $checkout->getUser())
                ->getQuery()
                ->setLockMode(LockMode::PESSIMISTIC_WRITE)
                ->getOneOrNullResult();

            if (!$wallet instanceof Wallet || $wallet->getBalanceCents() < $checkout->getAmountCents()) {
                throw new \LogicException('O saldo confirmado nao cobre o valor do checkout de visitante.');
            }

            $wallet->debit($checkout->getAmountCents());
            $order = (new Order())
                ->setUser($checkout->getUser())
                ->setService($checkout->getService())
                ->setTargetUrl($checkout->getTargetUrl())
                ->setQuantity($checkout->getQuantity())
                ->setAmountCents($checkout->getAmountCents())
                ->setStatus(Order::STATUS_PENDING);

            $transaction = (new WalletTransaction())
                ->setWallet($wallet)
                ->setType(TransactionType::DEBIT)
                ->setAmountCents($checkout->getAmountCents())
                ->setBalanceAfterCents($wallet->getBalanceCents())
                ->setDescription('Pedido criado por checkout Pix');

            $this->em->persist($order);
            $this->em->persist($transaction);
            $this->em->flush();
            $checkout->setOrder($order);

            return $order->getId();
        });

        if ($orderId !== null) {
            $this->bus->dispatch(new ProcessOrderMessage($orderId));
        }
    }
}
