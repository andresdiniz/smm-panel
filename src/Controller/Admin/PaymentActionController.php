<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Entity\Payment;
use App\Entity\Wallet;
use App\Entity\WalletTransaction;
use App\Enum\TransactionType;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('ROLE_ADMIN')]
#[Route('/admin/payment', name: 'admin_payment_')]
class PaymentActionController extends AbstractController
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly LoggerInterface $logger,
    ) {}

    /**
     * Aprova manualmente um pagamento pendente:
     *  1. Muda status do Payment para approved + seta paidAt
     *  2. Credita amountCents - feeCents na Wallet do usuário
     *  3. Registra WalletTransaction do tipo CREDIT
     */
    #[Route('/{id}/approve', name: 'approve', methods: ['POST'])]
    public function approve(int $id, Request $request): RedirectResponse
    {
        $token = $request->request->get('_token');
        if (!is_string($token) || !$this->isCsrfTokenValid('approve_payment_'.$id, $token)) {
            $this->addFlash('danger', 'Token inválido. Recarregue a página.');
            return $this->redirectToAdminList();
        }

        $payment = $this->em->find(Payment::class, $id);

        if (!$payment) {
            $this->addFlash('danger', "Pagamento #{$id} não encontrado.");
            return $this->redirectToAdminList();
        }

        $result = $this->em->wrapInTransaction(function () use ($payment): array {
            $gatewayResponse = $payment->getGatewayResponse();
            $this->em->refresh($payment, LockMode::PESSIMISTIC_WRITE);
            if ($gatewayResponse !== null) {
                $payment->setGatewayResponse($gatewayResponse);
            }

            if ($payment->getStatus() !== Payment::STATUS_PENDING) {
                return ['status' => 'already_processed'];
            }

            $wallet = $this->em->createQueryBuilder()
                ->select('w')
                ->from(Wallet::class, 'w')
                ->where('w.user = :user')
                ->setParameter('user', $payment->getUser())
                ->getQuery()
                ->setLockMode(LockMode::PESSIMISTIC_WRITE)
                ->getOneOrNullResult();
            if ($wallet === null) {
                return ['status' => 'no_wallet'];
            }

            $netCents = $payment->getAmountCents() - $payment->getFeeCents();
            if ($netCents <= 0) {
                throw new \DomainException('O valor líquido do pagamento deve ser positivo.');
            }

            $wallet->credit($netCents);
            $transaction = (new WalletTransaction())
                ->setWallet($wallet)
                ->setType(TransactionType::CREDIT)
                ->setAmountCents($netCents)
                ->setBalanceAfterCents($wallet->getBalanceCents())
                ->setDescription(sprintf(
                    'Depósito aprovado manualmente (Payment #%d via %s)',
                    $payment->getId(),
                    $payment->getMethod(),
                ));

            $payment->approve();
            $this->em->persist($transaction);

            return ['status' => 'approved', 'amount' => $netCents];
        });

        if ($result['status'] !== 'approved') {
            $message = $result['status'] === 'no_wallet'
                ? sprintf('Usuário %s não possui carteira criada.', $payment->getUser()->getEmail())
                : sprintf('Pagamento #%d já não está pendente.', $id);
            $this->addFlash($result['status'] === 'no_wallet' ? 'danger' : 'warning', $message);
            return $this->redirectToDetail($id);
        }

        $netCents = $result['amount'];

        $this->logger->warning('Pagamento aprovado manualmente pelo administrador.', [
            'payment_id' => $id,
            'admin' => $this->getUser()?->getUserIdentifier(),
            'credited_cents' => $netCents,
        ]);

        $this->addFlash('success', sprintf(
            'Pagamento #%d aprovado. R$ %.2f creditados para %s.',
            $id,
            $netCents / 100,
            $payment->getUser()->getName()
        ));

        return $this->redirectToDetail($id);
    }

    /**
     * Cancela manualmente um pagamento pendente.
     * Não movimenta carteira — pagamento ainda não tinha sido creditado.
     */
    #[Route('/{id}/cancel', name: 'cancel', methods: ['POST'])]
    public function cancel(int $id, Request $request): RedirectResponse
    {
        $token = $request->request->get('_token');
        if (!is_string($token) || !$this->isCsrfTokenValid('cancel_payment_'.$id, $token)) {
            $this->addFlash('danger', 'Token inválido. Recarregue a página.');
            return $this->redirectToAdminList();
        }

        $payment = $this->em->find(Payment::class, $id);

        if (!$payment) {
            $this->addFlash('danger', "Pagamento #{$id} não encontrado.");
            return $this->redirectToAdminList();
        }

        if ($payment->getStatus() !== Payment::STATUS_PENDING) {
            $this->addFlash('warning', sprintf(
                'Pagamento #%d não está pendente (status atual: %s).',
                $id,
                $payment->getStatus()
            ));
            return $this->redirectToDetail($id);
        }

        $payment->setStatus(Payment::STATUS_CANCELLED);
        $this->em->flush();

        $this->logger->info('Pagamento cancelado manualmente pelo administrador.', [
            'payment_id' => $id,
            'admin' => $this->getUser()?->getUserIdentifier(),
        ]);

        $this->addFlash('success', sprintf(
            'Pagamento #%d cancelado com sucesso.',
            $id
        ));

        return $this->redirectToDetail($id);
    }

    // ---------------------------------------------------------------------------
    // Redirecionamentos para as telas do admin (rotas admin_payment_*)
    // ---------------------------------------------------------------------------

    private function redirectToDetail(int $id): RedirectResponse
    {
        return $this->redirectToRoute('admin_payment_show', ['id' => $id]);
    }

    private function redirectToAdminList(): RedirectResponse
    {
        return $this->redirectToRoute('admin_payment_index');
    }
}
