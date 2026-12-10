<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Billing\Ledger\AsaasLedgerReport;
use App\Entity\Payment;
use App\Finance\FinanceReport;
use App\Repository\OrderRepository;
use App\Repository\ProviderCredentialRepository;
use App\Repository\UserRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[Route('/admin', name: 'admin_')]
#[IsGranted('ROLE_ADMIN')]
class DashboardController extends AbstractController
{
    private const WINDOW_DAYS = 30;

    public function __construct(
        private readonly OrderRepository              $orderRepo,
        private readonly UserRepository               $userRepo,
        private readonly ProviderCredentialRepository $credRepo,
        private readonly FinanceReport                $financeReport,
        private readonly EntityManagerInterface       $em,
        private readonly AsaasLedgerReport            $ledgerReport,
    ) {}

    #[Route('', name: 'dashboard', methods: ['GET'])]
    public function index(): Response
    {
        // Janela móvel de 30 dias, a mesma dos rótulos da tela.
        $today       = new \DateTimeImmutable('today');
        $tomorrow    = $today->modify('+1 day');
        $windowStart = $today->modify('-' . (self::WINDOW_DAYS - 1) . ' days');

        // Receita, custo e lucro vêm dos pedidos (mesma regra de /admin/financeiro).
        $period = $this->financeReport->totals($windowStart, $tomorrow);
        $day    = $this->financeReport->totals($today, $tomorrow);

        // Entradas e taxas: extrato real do Asaas quando já foi importado
        // (app:asaas:sync-ledger); senão, os pagamentos aprovados com taxa estimada.
        $ledger    = $this->ledgerReport->summary($windowStart, $tomorrow);
        $estimated = $this->approvedDeposits($windowStart, $tomorrow);
        $real      = $ledger['entries'] > 0;

        return $this->render('admin/dashboard.html.twig', [
            'usersCount'        => $this->userRepo->count([]),
            'newUsersToday'     => $this->userRepo->countCreatedToday(),
            'ordersTotal'       => $this->orderRepo->countThisMonth(),
            'ordersToday'       => $this->orderRepo->countToday(),
            'revenueCents'      => $period['total_revenue'],
            'revenueToday'      => $day['total_revenue'],
            'expensesCents'     => $period['total_cost'],
            'netProfitCents'    => $period['total_profit'],
            'ordersWithoutCost' => $period['without_cost'],
            'depositsCents'     => $real ? $ledger['received'] : $estimated['gross'],
            'depositsCount'     => $real ? $ledger['received_count'] : $estimated['count'],
            'feesCents'         => $real ? $ledger['fees'] : $estimated['fees'],
            'feesAreReal'       => $real,
            'feesByType'        => $ledger['fees_by_type'],
            'feeLabels'         => AsaasLedgerReport::LABELS,
            'statusCounts'      => $this->orderRepo->countAllByStatus(),
            'credentials'       => $this->credRepo->findAll(),
            'recentOrders'      => $this->orderRepo->findRecent(10),
            'recentUsers'       => $this->userRepo->findRecent(10),
        ]);
    }

    /**
     * @return array{gross: int, fees: int, count: int}
     */
    private function approvedDeposits(\DateTimeImmutable $start, \DateTimeImmutable $end): array
    {
        $row = $this->em->createQueryBuilder()
            ->select('COALESCE(SUM(p.amountCents), 0) AS gross', 'COALESCE(SUM(p.feeCents), 0) AS fees', 'COUNT(p.id) AS total')
            ->from(Payment::class, 'p')
            ->where('p.type = :type')
            ->andWhere('p.status = :status')
            ->andWhere('p.paidAt >= :start')
            ->andWhere('p.paidAt < :end')
            ->setParameter('type', Payment::TYPE_DEPOSIT)
            ->setParameter('status', Payment::STATUS_APPROVED)
            ->setParameter('start', $start)
            ->setParameter('end', $end)
            ->getQuery()
            ->getSingleResult();

        return [
            'gross' => (int) $row['gross'],
            'fees'  => (int) $row['fees'],
            'count' => (int) $row['total'],
        ];
    }
}
