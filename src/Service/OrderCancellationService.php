<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\Order;
use App\Entity\Wallet;
use App\Entity\WalletTransaction;
use App\Enum\TransactionType;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;

final class OrderCancellationService
{
    public function __construct(private readonly EntityManagerInterface $em) {}

    /**
     * Cancela o pedido e devolve o valor à carteira.
     * Se a parte não entregue já foi devolvida (refundUndelivered), devolve só o restante.
     *
     * @param string $source 'provider' (padrão) ou 'admin'; só muda a descrição da transação na carteira.
     */
    public function cancelAndRefund(int $orderId, string $reason, string $source = 'provider'): bool
    {
        $error = null;
        $cancelled = $this->em->wrapInTransaction(function () use ($orderId, $reason, $source, &$error): bool {
            /** @var Order|null $order */
            $order = $this->em->find(Order::class, $orderId, LockMode::PESSIMISTIC_WRITE);
            if ($order === null) {
                $error = sprintf('Pedido #%d não encontrado para cancelamento.', $orderId);
                return false;
            }

            if (in_array($order->getStatus(), [
                Order::STATUS_COMPLETED,
                Order::STATUS_CANCELLED,
                Order::STATUS_REFUNDED,
            ], true)) {
                return false;
            }

            $refundCents = max(0, $order->getAmountCents() - ($order->getPartialRefundCents() ?? 0));
            if ($refundCents > 0) {
                $wallet = $this->lockWallet($order);
                if ($wallet === null) {
                    $error = sprintf('Não existe carteira para reembolsar o pedido #%d.', $orderId);
                    return false;
                }

                $wallet->credit($refundCents);
                $this->em->persist((new WalletTransaction())
                    ->setWallet($wallet)
                    ->setType(TransactionType::REFUND)
                    ->setAmountCents($refundCents)
                    ->setBalanceAfterCents($wallet->getBalanceCents())
                    ->setDescription(sprintf(
                        'Reembolso automático — pedido #%d cancelado pelo %s',
                        $orderId,
                        $source === 'admin' ? 'administrador' : 'provider',
                    )));
            }

            $order->markAsFailed($reason);

            return true;
        });

        if ($error !== null) {
            throw new \DomainException($error);
        }

        return $cancelled;
    }

    /**
     * Devolve à carteira a parte NÃO entregue de um pedido parcial: valor × restantes ÷ quantidade,
     * arredondado para baixo em centavos. Só pode ser feito uma vez por pedido.
     *
     * @return int centavos devolvidos
     */
    public function refundUndelivered(int $orderId, string $source = 'admin'): int
    {
        $error = null;
        $refunded = 0;

        $this->em->wrapInTransaction(function () use ($orderId, $source, &$error, &$refunded): void {
            /** @var Order|null $order */
            $order = $this->em->find(Order::class, $orderId, LockMode::PESSIMISTIC_WRITE);
            if ($order === null) {
                $error = sprintf('Pedido #%d não encontrado.', $orderId);
                return;
            }
            if ($order->getStatus() !== Order::STATUS_PARTIAL) {
                $error = 'Só pedidos com status Parcial têm parte não entregue para devolver.';
                return;
            }
            if ($order->getPartialRefundCents() !== null) {
                $error = 'A parte não entregue deste pedido já foi devolvida.';
                return;
            }

            $quantity = $order->getQuantity();
            $remains = min($order->getRemains() ?? 0, $quantity);
            if ($quantity <= 0 || $remains <= 0) {
                $error = 'Este pedido não tem quantidade não entregue.';
                return;
            }

            $cents = intdiv($order->getAmountCents() * $remains, $quantity);
            if ($cents <= 0) {
                $error = 'O valor a devolver é zero.';
                return;
            }

            $wallet = $this->lockWallet($order);
            if ($wallet === null) {
                $error = sprintf('Não existe carteira para reembolsar o pedido #%d.', $orderId);
                return;
            }

            $wallet->credit($cents);
            $this->em->persist((new WalletTransaction())
                ->setWallet($wallet)
                ->setType(TransactionType::REFUND)
                ->setAmountCents($cents)
                ->setBalanceAfterCents($wallet->getBalanceCents())
                ->setDescription(sprintf(
                    'Reembolso da parte não entregue — pedido #%d (%d de %d unidades) pelo %s',
                    $orderId,
                    $remains,
                    $quantity,
                    $source === 'admin' ? 'administrador' : 'sistema',
                )));

            $order->setPartialRefundCents($cents);
            $refunded = $cents;
        });

        if ($error !== null) {
            throw new \DomainException($error);
        }

        return $refunded;
    }

    private function lockWallet(Order $order): ?Wallet
    {
        /** @var Wallet|null $wallet */
        $wallet = $this->em->createQueryBuilder()
            ->select('w')
            ->from(Wallet::class, 'w')
            ->where('w.user = :user')
            ->setParameter('user', $order->getUser())
            ->getQuery()
            ->setLockMode(LockMode::PESSIMISTIC_WRITE)
            ->getOneOrNullResult();

        return $wallet;
    }
}
