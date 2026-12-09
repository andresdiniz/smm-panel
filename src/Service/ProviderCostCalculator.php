<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\Service;

/**
 * Calcula o custo do provedor de um pedido a partir do preço ATUAL do serviço.
 *
 * O preço de venda é custo × (1 + lucro%). Logo: custo = valor do pedido ÷ (1 + lucro%).
 * Usa o lucro do serviço; sem ele, o lucro padrão do provedor (mesma regra do
 * ServicePriceSyncService).
 */
final class ProviderCostCalculator
{
    public function __construct(private readonly ServicePriceSyncService $priceSync)
    {
    }

    public function forAmount(Service $service, int $amountCents): int
    {
        $profitPercent = $service->getProfitPercent()
            ?? (float) $this->priceSync->getProviderConfig($service)['default_profit_percent'];

        $divisor = 1 + (max(-99.0, $profitPercent) / 100);

        return (int) round($amountCents / $divisor);
    }
}
