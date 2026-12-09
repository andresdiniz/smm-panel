<?php

declare(strict_types=1);

namespace App\EventListener;

use App\Entity\Order;
use App\Service\ProviderCostCalculator;
use Doctrine\ORM\Events;
use Psr\Log\LoggerInterface;
use Symfony\Bridge\Doctrine\Attribute\AsEntityListener;

/**
 * Grava o custo do provedor em todo pedido novo, no momento em que ele é criado.
 * Nunca bloqueia a criação do pedido: em caso de erro o custo fica nulo.
 */
#[AsEntityListener(event: Events::prePersist, entity: Order::class)]
final class OrderProviderCostListener
{
    public function __construct(
        private readonly ProviderCostCalculator $calculator,
        private readonly LoggerInterface $logger,
    ) {
    }

    public function __invoke(Order $order): void
    {
        if ($order->getProviderCostCents() !== null) {
            return;
        }

        try {
            $order->setProviderCostCents(
                $this->calculator->forAmount($order->getService(), $order->getAmountCents())
            );
            $order->setProviderCostEstimated(false);
        } catch (\Throwable $e) {
            $this->logger->warning('Não foi possível calcular o custo do provedor do pedido.', [
                'service_id' => $order->getService()->getId(),
                'error' => $e->getMessage(),
            ]);
        }
    }
}
