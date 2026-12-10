<?php

declare(strict_types=1);

namespace App\Billing\Ledger;

use App\Billing\AsaasGateway;
use App\Billing\DynamicGatewayLoader;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;

/**
 * Importa o extrato real da conta Asaas para asaas_ledger_entries.
 * É idempotente: lançamentos já importados (mesmo id do Asaas) são ignorados.
 */
final class AsaasLedgerSyncService
{
    private const PAGE_SIZE = 100;
    private const MAX_PAGES = 200;

    public function __construct(
        private readonly DynamicGatewayLoader $gateways,
        private readonly Connection $connection,
    ) {
    }

    /**
     * @return int quantidade de lançamentos novos gravados
     */
    public function sync(\DateTimeImmutable $start, \DateTimeImmutable $finish): int
    {
        $gateway = $this->gateways->load('asaas');
        if (!$gateway instanceof AsaasGateway) {
            throw new \RuntimeException('O gateway Asaas não está disponível.');
        }

        $imported = 0;
        $offset = 0;

        for ($page = 0; $page < self::MAX_PAGES; $page++) {
            $response = $gateway->fetchFinancialTransactions($start, $finish, $offset, self::PAGE_SIZE);
            $items = is_array($response['data'] ?? null) ? $response['data'] : [];

            foreach ($items as $item) {
                if (is_array($item) && $this->store($item)) {
                    $imported++;
                }
            }

            if (($response['hasMore'] ?? false) !== true || $items === []) {
                break;
            }

            $offset += self::PAGE_SIZE;
        }

        return $imported;
    }

    /**
     * @param array<string, mixed> $item
     */
    private function store(array $item): bool
    {
        $id = $item['id'] ?? null;
        $type = $item['type'] ?? null;
        $date = $item['date'] ?? null;
        if (!is_string($id) || $id === '' || !is_string($type) || $type === '' || !is_string($date) || $date === '') {
            return false;
        }

        $description = $item['description'] ?? null;
        $paymentId = $item['paymentId'] ?? null;

        try {
            $this->connection->insert('asaas_ledger_entries', [
                'asaas_id' => mb_substr($id, 0, 64),
                'entry_type' => mb_substr($type, 0, 80),
                'value_cents' => (int) round(((float) ($item['value'] ?? 0)) * 100),
                'balance_cents' => isset($item['balance']) ? (int) round(((float) $item['balance']) * 100) : null,
                'entry_date' => mb_substr($date, 0, 10),
                'description' => is_string($description) ? mb_substr($description, 0, 255) : null,
                'payment_external_id' => is_string($paymentId) && $paymentId !== '' ? mb_substr($paymentId, 0, 64) : null,
                'imported_at' => (new \DateTimeImmutable())->format('Y-m-d H:i:s'),
            ]);
        } catch (UniqueConstraintViolationException) {
            return false;
        }

        return true;
    }
}
