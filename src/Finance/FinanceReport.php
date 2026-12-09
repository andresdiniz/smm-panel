<?php

declare(strict_types=1);

namespace App\Finance;

use Doctrine\DBAL\Connection;

/**
 * Resumo financeiro dos pedidos: ganhos brutos, custos do provedor e ganhos líquidos.
 *
 * Entram os pedidos em andamento, concluídos e parciais. Cancelados, reembolsados
 * e pendentes ficam de fora. Em pedidos parciais conta só a parte entregue.
 * Valores em centavos de BRL. Intervalo: [from, to) .
 */
final class FinanceReport
{
    private const STATUSES = "('processing', 'in_progress', 'completed', 'partial')";

    /** Fração entregue do pedido: 1 para os demais status. */
    private const FRACTION = "CASE WHEN o.status = 'partial' AND o.quantity > 0
        THEN GREATEST(0, o.quantity - COALESCE(o.remains, 0)) / o.quantity ELSE 1 END";

    public function __construct(private readonly Connection $connection)
    {
    }

    /**
     * @return array{total_orders:int,total_revenue:int,total_cost:int,total_profit:int,without_cost:int,estimated:int}
     */
    public function totals(\DateTimeImmutable $from, \DateTimeImmutable $to): array
    {
        $row = $this->connection->fetchAssociative(
            'SELECT COUNT(o.id) AS total_orders,
                    COALESCE(SUM(ROUND(o.amount_cents * (' . self::FRACTION . '))), 0) AS total_revenue,
                    COALESCE(SUM(ROUND(COALESCE(o.provider_cost_cents, 0) * (' . self::FRACTION . '))), 0) AS total_cost,
                    COALESCE(SUM(o.provider_cost_cents IS NULL), 0) AS without_cost,
                    COALESCE(SUM(o.provider_cost_estimated), 0) AS estimated
             FROM orders o
             WHERE o.status IN ' . self::STATUSES . '
               AND o.created_at >= :from AND o.created_at < :to',
            $this->params($from, $to)
        ) ?: [];

        $revenue = (int) ($row['total_revenue'] ?? 0);
        $cost = (int) ($row['total_cost'] ?? 0);

        return [
            'total_orders' => (int) ($row['total_orders'] ?? 0),
            'total_revenue' => $revenue,
            'total_cost' => $cost,
            'total_profit' => $revenue - $cost,
            'without_cost' => (int) ($row['without_cost'] ?? 0),
            'estimated' => (int) ($row['estimated'] ?? 0),
        ];
    }

    /**
     * @return list<array{provider:string,orders:int,revenue:int,cost:int,profit:int}>
     */
    public function byProvider(\DateTimeImmutable $from, \DateTimeImmutable $to): array
    {
        $rows = $this->connection->fetchAllAssociative(
            "SELECT COALESCE(s.provider_slug, 'sem provedor') AS provider,
                    COUNT(o.id) AS orders,
                    COALESCE(SUM(ROUND(o.amount_cents * (" . self::FRACTION . "))), 0) AS revenue,
                    COALESCE(SUM(ROUND(COALESCE(o.provider_cost_cents, 0) * (" . self::FRACTION . "))), 0) AS cost
             FROM orders o
             INNER JOIN services s ON s.id = o.service_id
             WHERE o.status IN " . self::STATUSES . "
               AND o.created_at >= :from AND o.created_at < :to
             GROUP BY provider
             ORDER BY revenue DESC",
            $this->params($from, $to)
        );

        return array_map(static fn (array $r): array => [
            'provider' => (string) $r['provider'],
            'orders' => (int) $r['orders'],
            'revenue' => (int) $r['revenue'],
            'cost' => (int) $r['cost'],
            'profit' => (int) $r['revenue'] - (int) $r['cost'],
        ], $rows);
    }

    /**
     * @return list<array{day:string,orders:int,revenue:int,cost:int,profit:int}>
     */
    public function byDay(\DateTimeImmutable $from, \DateTimeImmutable $to): array
    {
        $rows = $this->connection->fetchAllAssociative(
            'SELECT DATE(o.created_at) AS day,
                    COUNT(o.id) AS orders,
                    COALESCE(SUM(ROUND(o.amount_cents * (' . self::FRACTION . '))), 0) AS revenue,
                    COALESCE(SUM(ROUND(COALESCE(o.provider_cost_cents, 0) * (' . self::FRACTION . '))), 0) AS cost
             FROM orders o
             WHERE o.status IN ' . self::STATUSES . '
               AND o.created_at >= :from AND o.created_at < :to
             GROUP BY day
             ORDER BY day DESC',
            $this->params($from, $to)
        );

        return array_map(static fn (array $r): array => [
            'day' => (string) $r['day'],
            'orders' => (int) $r['orders'],
            'revenue' => (int) $r['revenue'],
            'cost' => (int) $r['cost'],
            'profit' => (int) $r['revenue'] - (int) $r['cost'],
        ], $rows);
    }

    /**
     * @return array{from:string,to:string}
     */
    private function params(\DateTimeImmutable $from, \DateTimeImmutable $to): array
    {
        return [
            'from' => $from->format('Y-m-d H:i:s'),
            'to' => $to->format('Y-m-d H:i:s'),
        ];
    }
}
