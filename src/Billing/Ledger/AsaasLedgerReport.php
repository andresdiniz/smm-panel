<?php

declare(strict_types=1);

namespace App\Billing\Ledger;

use Doctrine\DBAL\Connection;

/**
 * Resume o extrato real do Asaas (asaas_ledger_entries) em um período.
 */
final class AsaasLedgerReport
{
    /** Tipos que não têm 'FEE' no nome, mas entram no custo da conta (ou o reduzem). */
    private const EXTRA_COST_TYPES = [
        'PROMOTIONAL_CODE_CREDIT',
        'PROMOTIONAL_CODE_DEBIT',
        'FREE_PAYMENT_USE',
        'CREDIT_BUREAU_REPORT',
        'DEBT_RECOVERY_NEGOTIATION_FINANCIAL_CHARGES',
    ];

    public const LABELS = [
        'PAYMENT_FEE' => 'Taxa de boleto, cartão ou Pix',
        'PAYMENT_FEE_REVERSAL' => 'Estorno de taxa de cobrança',
        'PAYMENT_SMS_NOTIFICATION_FEE' => 'SMS de cobrança',
        'PAYMENT_MESSAGING_NOTIFICATION_FEE' => 'Mensageria de fatura',
        'INSTANT_TEXT_MESSAGE_FEE' => 'WhatsApp',
        'PHONE_CALL_NOTIFICATION_FEE' => 'Notificação por voz',
        'POSTAL_SERVICE_FEE' => 'Envio de boleto pelos Correios',
        'PIX_TRANSACTION_CREDIT_FEE' => 'Taxa de Pix recebido',
        'TRANSFER_FEE' => 'Taxa de transferência',
        'REFUND_REQUEST_FEE' => 'Taxa de estorno de fatura',
        'RECEIVABLE_ANTICIPATION_FEE' => 'Taxa de antecipação',
        'INVOICE_FEE' => 'Nota fiscal de serviço',
        'CONTRACTED_CUSTOMER_PLAN_FEE' => 'Mensalidade do plano',
        'ACCOUNT_INACTIVITY_FEE' => 'Conta inativa',
        'CREDIT_BUREAU_REPORT' => 'Consulta Serasa',
        'PROMOTIONAL_CODE_CREDIT' => 'Desconto promocional na taxa',
        'FREE_PAYMENT_USE' => 'Estorno por campanha promocional',
    ];

    public function __construct(private readonly Connection $connection)
    {
    }

    public static function isCostType(string $type): bool
    {
        return str_contains($type, 'FEE') || in_array($type, self::EXTRA_COST_TYPES, true);
    }

    /**
     * @return array{entries: int, received: int, received_count: int, reversals: int, fees: int, fees_by_type: array<string, int>}
     */
    public function summary(\DateTimeImmutable $start, \DateTimeImmutable $end): array
    {
        $rows = $this->connection->fetchAllAssociative(
            'SELECT entry_type, COUNT(*) AS total, SUM(value_cents) AS cents
             FROM asaas_ledger_entries
             WHERE entry_date >= :start AND entry_date < :end
             GROUP BY entry_type',
            ['start' => $start->format('Y-m-d'), 'end' => $end->format('Y-m-d')],
        );

        $entries = 0;
        $received = 0;
        $receivedCount = 0;
        $reversals = 0;
        $feesByType = [];

        foreach ($rows as $row) {
            $type = (string) $row['entry_type'];
            $cents = (int) $row['cents'];
            $entries += (int) $row['total'];

            if ($type === 'PAYMENT_RECEIVED') {
                $received += $cents;
                $receivedCount += (int) $row['total'];
            } elseif ($type === 'PAYMENT_REVERSAL') {
                $reversals += $cents;
            } elseif (self::isCostType($type)) {
                // Custo = valor com sinal invertido: tarifa (negativa) vira custo positivo; estorno reduz.
                $feesByType[$type] = -$cents;
            }
        }

        arsort($feesByType);

        return [
            'entries' => $entries,
            'received' => $received,
            'received_count' => $receivedCount,
            'reversals' => $reversals,
            'fees' => array_sum($feesByType),
            'fees_by_type' => $feesByType,
        ];
    }
}
