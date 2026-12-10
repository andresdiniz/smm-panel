<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Entity\Order;
use App\Service\BrowserPushNotificationService;
use App\Service\OrderCancellationService;
use Doctrine\ORM\EntityManagerInterface;
use Knp\Component\Pager\PaginatorInterface;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[Route('/admin/pedidos', name: 'admin_order_')]
#[IsGranted('ROLE_ADMIN')]
class AdminOrderController extends AbstractController
{
    private const STATUSES = [
        Order::STATUS_PENDING,
        Order::STATUS_PROCESSING,
        Order::STATUS_IN_PROGRESS,
        Order::STATUS_COMPLETED,
        Order::STATUS_PARTIAL,
        Order::STATUS_CANCELLED,
        Order::STATUS_REFUNDED,
    ];

    /** Status finais: não podem mais mudar (evita reembolso em duplicidade). */
    private const LOCKED = [Order::STATUS_CANCELLED, Order::STATUS_REFUNDED];

    /** Só nesses status o pedido pode ser cancelado com reembolso integral. */
    private const CANCELLABLE = [Order::STATUS_PENDING, Order::STATUS_PROCESSING, Order::STATUS_IN_PROGRESS];

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly PaginatorInterface     $paginator,
        private readonly BrowserPushNotificationService $browserPush,
        private readonly OrderCancellationService $cancellation,
        private readonly LoggerInterface $logger,
    ) {}

    #[Route('', name: 'index', methods: ['GET'])]
    public function index(Request $request): Response
    {
        $status = $request->query->get('status');
        $search = $request->query->get('q');
        if (!is_string($status) || !in_array($status, self::STATUSES, true)) {
            $status = null;
        }
        if (!is_string($search)) {
            $search = null;
        }

        $qb = $this->em->getRepository(Order::class)
            ->createQueryBuilder('o')
            ->leftJoin('o.user', 'u')
            ->leftJoin('o.service', 's')
            ->addSelect('u', 's')
            ->orderBy('o.createdAt', 'DESC');

        if ($status) {
            $qb->andWhere('o.status = :status')->setParameter('status', $status);
        }
        if ($search) {
            $qb->andWhere('o.id = :id OR u.email LIKE :q OR u.name LIKE :q OR o.externalOrderId LIKE :q')
               ->setParameter('id', is_numeric($search) ? (int)$search : -1)
               ->setParameter('q', '%'.$search.'%');
        }

        $pagination = $this->paginator->paginate($qb, $request->query->getInt('page', 1), 30);

        return $this->render('admin/order/index.html.twig', [
            'pagination' => $pagination,
            'status'     => $status,
            'search'     => $search,
            'statuses'   => self::STATUSES,
        ]);
    }

    #[Route('/{id}', name: 'show', methods: ['GET'])]
    public function show(Order $order): Response
    {
        return $this->render('admin/order/show.html.twig', ['order' => $order]);
    }

    #[Route('/{id}/edit', name: 'edit', methods: ['GET', 'POST'])]
    public function edit(Order $order, Request $request): Response
    {
        if ($request->isMethod('POST')) {
            $token = $request->request->get('_token');
            if (!is_string($token) || !$this->isCsrfTokenValid('edit_order_'.$order->getId(), $token)) {
                return $this->editError($order, 'Sessão expirada. Recarregue a página e tente novamente.');
            }

            $previousStatus = $order->getStatus();
            $newStatus = $request->request->get('status', $previousStatus);
            if (!is_string($newStatus) || !in_array($newStatus, self::STATUSES, true)) {
                return $this->editError($order, 'Status inválido.');
            }

            $remains = null;
            $remainsInput = $request->request->get('remains');
            if (is_string($remainsInput) && $remainsInput !== '') {
                if (!ctype_digit($remainsInput) || (int) $remainsInput > $order->getQuantity()) {
                    return $this->editError($order, 'Restantes deve ser um número entre 0 e a quantidade do pedido.');
                }
                $remains = (int) $remainsInput;
            }

            $extId = $request->request->get('externalOrderId');
            if ($extId !== null && (!is_string($extId) || mb_strlen($extId) > 120)) {
                return $this->editError($order, 'O ID externo deve ter até 120 caracteres.');
            }

            if ($newStatus !== $previousStatus) {
                if (in_array($previousStatus, self::LOCKED, true)) {
                    return $this->editError($order, 'Pedidos cancelados ou reembolsados não podem mudar de status.');
                }

                if (in_array($newStatus, self::LOCKED, true)) {
                    if (!in_array($previousStatus, self::CANCELLABLE, true)) {
                        return $this->editError($order, 'Só é possível cancelar pedidos pendentes, em processamento ou em andamento. Para pedidos concluídos ou parciais, ajuste a carteira do cliente manualmente.');
                    }

                    try {
                        $done = $this->cancellation->cancelAndRefund($order->getId(), 'Cancelado pelo administrador', 'admin');
                    } catch (\DomainException $e) {
                        return $this->editError($order, $e->getMessage());
                    }
                    if (!$done) {
                        return $this->editError($order, 'O pedido mudou de status enquanto você editava. Recarregue a página.');
                    }

                    if ($newStatus === Order::STATUS_REFUNDED) {
                        $order->setStatus(Order::STATUS_REFUNDED);
                    }
                } else {
                    $order->setStatus($newStatus);
                }
            }

            if ($extId !== null) {
                $order->setExternalOrderId($extId !== '' ? $extId : null);
            }
            if ($remains !== null) {
                $order->setRemains($remains);
            }
            $this->em->flush();

            $this->logger->info('Pedido alterado pelo administrador.', [
                'order_id' => $order->getId(),
                'admin' => $this->getUser()?->getUserIdentifier(),
                'status_from' => $previousStatus,
                'status_to' => $order->getStatus(),
                'external_order_id' => $order->getExternalOrderId(),
                'remains' => $order->getRemains(),
            ]);

            if ($previousStatus !== $order->getStatus()) {
                $this->browserPush->notifyUser(
                    $order->getUser()->getId(),
                    'order',
                    'Status do pedido atualizado',
                    sprintf('O pedido #%d agora está: %s.', $order->getId(), $order->getStatus()),
                    '/order/'.$order->getId(),
                );
            }

            $message = 'Pedido #'.$order->getId().' atualizado.';
            if (in_array($order->getStatus(), self::LOCKED, true) && !in_array($previousStatus, self::LOCKED, true)) {
                $message .= ' O valor do pedido foi devolvido à carteira do cliente.';
            }
            $this->addFlash('success', $message);

            return $this->redirectToRoute('admin_order_show', ['id' => $order->getId()]);
        }

        return $this->render('admin/order/edit.html.twig', [
            'order'    => $order,
            'statuses' => self::STATUSES,
        ]);
    }

    /**
     * Cancela o pedido e devolve o valor integral à carteira do cliente.
     */
    #[Route('/{id}/cancel', name: 'cancel', methods: ['POST'])]
    public function cancel(Order $order, Request $request): Response
    {
        $token = $request->request->get('_token');
        if (!is_string($token) || !$this->isCsrfTokenValid('cancel_order_'.$order->getId(), $token)) {
            return $this->showError($order, 'Sessão expirada. Recarregue a página e tente novamente.');
        }

        if (!in_array($order->getStatus(), self::CANCELLABLE, true)) {
            return $this->showError($order, 'Só é possível cancelar pedidos pendentes, em processamento ou em andamento.');
        }

        $amount = $order->getAmountCents();
        try {
            $done = $this->cancellation->cancelAndRefund($order->getId(), 'Cancelado pelo administrador', 'admin');
        } catch (\DomainException $e) {
            return $this->showError($order, $e->getMessage());
        }
        if (!$done) {
            return $this->showError($order, 'O pedido mudou de status. Recarregue a página.');
        }

        $this->logger->info('Pedido cancelado pelo administrador com reembolso.', [
            'order_id' => $order->getId(),
            'admin' => $this->getUser()?->getUserIdentifier(),
            'refund_cents' => $amount,
        ]);

        $this->browserPush->notifyUser(
            $order->getUser()->getId(),
            'order',
            'Pedido cancelado',
            sprintf('O pedido #%d foi cancelado e o valor voltou para a sua carteira.', $order->getId()),
            '/order/'.$order->getId(),
        );

        $this->addFlash('success', sprintf(
            'Pedido #%d cancelado. R$ %s devolvidos à carteira do cliente.',
            $order->getId(),
            number_format($amount / 100, 2, ',', '.'),
        ));

        return $this->redirectToRoute('admin_order_show', ['id' => $order->getId()]);
    }

    /**
     * Devolve à carteira só a parte não entregue de um pedido parcial (uma vez por pedido).
     */
    #[Route('/{id}/refund-partial', name: 'refund_partial', methods: ['POST'])]
    public function refundPartial(Order $order, Request $request): Response
    {
        $token = $request->request->get('_token');
        if (!is_string($token) || !$this->isCsrfTokenValid('refund_partial_'.$order->getId(), $token)) {
            return $this->showError($order, 'Sessão expirada. Recarregue a página e tente novamente.');
        }

        try {
            $cents = $this->cancellation->refundUndelivered($order->getId(), 'admin');
        } catch (\DomainException $e) {
            return $this->showError($order, $e->getMessage());
        }

        $this->logger->info('Parte não entregue devolvida pelo administrador.', [
            'order_id' => $order->getId(),
            'admin' => $this->getUser()?->getUserIdentifier(),
            'refund_cents' => $cents,
            'remains' => $order->getRemains(),
            'quantity' => $order->getQuantity(),
        ]);

        $this->addFlash('success', sprintf(
            'Parte não entregue do pedido #%d devolvida: R$ %s.',
            $order->getId(),
            number_format($cents / 100, 2, ',', '.'),
        ));

        return $this->redirectToRoute('admin_order_show', ['id' => $order->getId()]);
    }

    /**
     * Pedidos não são excluídos: a linha é a base do relatório financeiro e da carteira.
     * Para encerrar um pedido, use Cancelar e reembolsar.
     */
    #[Route('/{id}/delete', name: 'delete', methods: ['POST'])]
    public function delete(Order $order): Response
    {
        $this->addFlash('error', 'Pedidos não são excluídos para preservar o histórico financeiro. Para encerrar o pedido e devolver o saldo, use Cancelar e reembolsar.');

        return $this->redirectToRoute('admin_order_show', ['id' => $order->getId()]);
    }

    private function editError(Order $order, string $message): RedirectResponse
    {
        $this->addFlash('error', $message);

        return $this->redirectToRoute('admin_order_edit', ['id' => $order->getId()]);
    }

    private function showError(Order $order, string $message): RedirectResponse
    {
        $this->addFlash('error', $message);

        return $this->redirectToRoute('admin_order_show', ['id' => $order->getId()]);
    }
}
