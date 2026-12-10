<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Finance\FinanceReport;
use App\Repository\OrderRepository;
use App\Repository\ProviderCredentialRepository;
use App\Repository\ServiceRepository;
use App\Repository\UserRepository;
use App\Repository\WalletTransactionRepository;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[Route('/admin', name: 'admin_')]
#[IsGranted('ROLE_ADMIN')]
class DashboardController extends AbstractController
{
    public function __construct(
        private readonly OrderRepository              $orderRepo,
        private readonly UserRepository               $userRepo,
        private readonly ServiceRepository            $serviceRepo,
        private readonly WalletTransactionRepository  $txRepo,
        private readonly ProviderCredentialRepository $credRepo,
        private readonly FinanceReport                $financeReport,
    ) {}

    #[Route('', name: 'dashboard', methods: ['GET'])]
    public function index(): Response
    {
        $wallet = $this->txRepo->getDashboardSummary();

        // Receita, custo e lucro vêm dos pedidos (mesma regra de /admin/financeiro).
        // Antes: receita = depósitos e despesas = débitos de carteira, o que não é lucro.
        $monthStart = new \DateTimeImmutable('first day of this month midnight');
        $monthEnd   = new \DateTimeImmutable('first day of next month midnight');
        $today      = new \DateTimeImmutable('today');
        $tomorrow   = $today->modify('+1 day');

        $month = $this->financeReport->totals($monthStart, $monthEnd);
        $day   = $this->financeReport->totals($today, $tomorrow);

        return $this->render('admin/dashboard.html.twig', [
            'usersCount'      => $this->userRepo->count([]),
            'newUsersToday'   => $this->userRepo->countCreatedToday(),
            'ordersTotal'     => $this->orderRepo->countThisMonth(),
            'ordersToday'     => $this->orderRepo->countToday(),
            'revenueCents'    => $month['total_revenue'],
            'revenueToday'    => $day['total_revenue'],
            'expensesCents'   => $month['total_cost'],
            'feesCents'       => $wallet['fees_month'],
            'netProfitCents'  => $month['total_profit'],
            'depositsCents'   => $wallet['credit_month'],
            'ordersWithoutCost' => $month['without_cost'],
            'statusCounts'    => $this->orderRepo->countAllByStatus(),
            'credentials'     => $this->credRepo->findAll(),
            'recentOrders'    => $this->orderRepo->findRecent(10),
            'recentUsers'     => $this->userRepo->findRecent(10),
        ]);
    }
}
