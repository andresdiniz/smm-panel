<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Finance\FinanceReport;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[Route('/admin/financeiro', name: 'admin_finance_')]
#[IsGranted('ROLE_ADMIN')]
class AdminFinanceController extends AbstractController
{
    private const PERIODS = [
        'today' => 'Hoje',
        '7d' => '7 dias',
        '30d' => '30 dias',
        'month' => 'Este mês',
        'last_month' => 'Mês passado',
    ];

    public function __construct(private readonly FinanceReport $report)
    {
    }

    #[Route('', name: 'index', methods: ['GET'])]
    public function index(Request $request): Response
    {
        [$from, $to, $period] = $this->resolvePeriod($request);

        $totals = $this->report->totals($from, $to);
        $margin = $totals['total_revenue'] > 0
            ? round($totals['total_profit'] / $totals['total_revenue'] * 100, 1)
            : null;

        return $this->render('admin/finance/index.html.twig', [
            'periods' => self::PERIODS,
            'period' => $period,
            'from' => $from,
            'periodEnd' => $to->modify('-1 day'),
            'totals' => $totals,
            'margin' => $margin,
            'byProvider' => $this->report->byProvider($from, $to),
            'byDay' => $this->report->byDay($from, $to),
        ]);
    }

    /**
     * @return array{0:\DateTimeImmutable,1:\DateTimeImmutable,2:string} from, to (exclusivo), período
     */
    private function resolvePeriod(Request $request): array
    {
        $today = new \DateTimeImmutable('today');
        $tomorrow = $today->modify('+1 day');

        $fromInput = (string) $request->query->get('from', '');
        $toInput = (string) $request->query->get('to', '');
        if ($fromInput !== '' && $toInput !== '') {
            $from = \DateTimeImmutable::createFromFormat('!Y-m-d', $fromInput);
            $to = \DateTimeImmutable::createFromFormat('!Y-m-d', $toInput);
            if ($from !== false && $to !== false && $from <= $to) {
                return [$from, $to->modify('+1 day'), 'custom'];
            }
        }

        $period = (string) $request->query->get('period', 'month');
        if (!isset(self::PERIODS[$period])) {
            $period = 'month';
        }

        return match ($period) {
            'today' => [$today, $tomorrow, $period],
            '7d' => [$today->modify('-6 days'), $tomorrow, $period],
            '30d' => [$today->modify('-29 days'), $tomorrow, $period],
            'last_month' => [
                new \DateTimeImmutable('first day of last month midnight'),
                new \DateTimeImmutable('first day of this month midnight'),
                $period,
            ],
            default => [
                new \DateTimeImmutable('first day of this month midnight'),
                new \DateTimeImmutable('first day of next month midnight'),
                'month',
            ],
        };
    }
}
