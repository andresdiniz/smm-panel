<?php

declare(strict_types=1);

namespace App\Controller\Ai;

use App\Entity\Order;
use App\Entity\OrderLog;
use App\Entity\Service;
use App\Entity\Wallet;
use App\Entity\WalletTransaction;
use App\Enum\TransactionType;
use App\Message\Order\SyncOrderStatusMessage;
use App\Repository\WalletRepository;
use App\Smm\Exception\ProviderBusinessException;
use App\Smm\SmmProviderRegistry;
use App\Service\BrowserPushNotificationService;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DelayStamp;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

class AiController extends AbstractController
{
    private const FIRST_SYNC_DELAY_MS = 120_000;

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly WalletRepository $walletRepository,
        private readonly SmmProviderRegistry $registry,
        private readonly MessageBusInterface $bus,
        private readonly LoggerInterface $logger,
        private readonly BrowserPushNotificationService $browserPush,
    ) {
    }

    #[Route('/api/ai/health', name: 'api_ai_health', methods: ['GET'])]
    public function health(): JsonResponse
    {
        return $this->json([
            'status' => 'ok',
            'provider' => 'achei-reviews-assistant',
            'services_available' => true,
            'order_creation' => true,
        ]);
    }

    #[Route('/api/ai/services', name: 'api_ai_services', methods: ['GET'])]
    public function services(): JsonResponse
    {
        $services = $this->entityManager
            ->getRepository(Service::class)
            ->findBy(['active' => true], ['name' => 'ASC']);

        return $this->json([
            'services' => array_map(fn(Service $service): array => $this->serializeService($service), $services),
        ]);
    }

    #[Route('/api/ai/order/preview', name: 'api_ai_order_preview', methods: ['POST'])]
    public function preview(Request $request): JsonResponse
    {
        $data = $this->getJsonBody($request);
        $service = $this->findService($data['service_slug'] ?? null);
        $quantity = $this->validateQuantity($service, $data['quantity'] ?? null);
        $target = $this->validateTarget($data['target'] ?? null);

        return $this->json([
            'service' => $this->serializeService($service),
            'quantity' => $quantity,
            'target' => $target,
            'total' => $service->calculatePriceCents($quantity) / 100,
            'currency' => 'BRL',
            'requires_confirmation' => true,
        ]);
    }

    #[Route('/api/ai/order/create', name: 'api_ai_order_create', methods: ['POST'])]
    #[IsGranted('IS_AUTHENTICATED_FULLY')]
    public function create(Request $request): JsonResponse
    {
        $data = $this->getJsonBody($request);

        if (($data['confirmed'] ?? false) !== true) {
            return $this->json([
                'error' => 'confirmation_required',
                'message' => 'Confirme o serviço, a quantidade e o link antes de criar o pedido.',
            ], 422);
        }

        $user = $this->getUser();
        $service = $this->findService($data['service_slug'] ?? null);
        $quantity = $this->validateQuantity($service, $data['quantity'] ?? null);
        $target = $this->validateTarget($data['target'] ?? null);

        $amountCents = $service->calculatePriceCents($quantity);
        $wallet = $this->walletRepository->findOneByUser($user);

        if (!$wallet || $wallet->getBalanceCents() < $amountCents) {
            return $this->json([
                'error' => 'insufficient_balance',
                'message' => 'Saldo insuficiente. Recarregue sua carteira.',
                'required' => $amountCents / 100,
                'currency' => 'BRL',
            ], 402);
        }

        $slug = $service->getProviderSlug();

        if (!$slug || !$this->registry->has($slug)) {
            return $this->json([
                'error' => 'provider_unavailable',
                'message' => 'Serviço temporariamente indisponível.',
            ], 503);
        }

        $order = new Order();
        $order->setUser($user);
        $order->setService($service);
        $order->setQuantity($quantity);
        $order->setTargetUrl($target);
        $order->setAmountCents($amountCents);
        $order->setStatus(Order::STATUS_PENDING);

        try {
            $this->entityManager->wrapInTransaction(function () use ($wallet, $amountCents, $order): void {
                $this->entityManager->refresh($wallet, LockMode::PESSIMISTIC_WRITE);
                $wallet->debit($amountCents);
                $this->entityManager->persist($order);
                $this->entityManager->persist($wallet);
            });
        } catch (\DomainException) {
            return $this->json([
                'error' => 'insufficient_balance',
                'message' => 'Saldo insuficiente. Recarregue sua carteira.',
            ], 402);
        }

        $provider = $this->registry->get($slug);
        $startedAt = (int) round(microtime(true) * 1000);

        try {
            $externalId = $provider->addOrder(
                $service->getExternalServiceId(),
                $order->getTargetUrl(),
                $order->getQuantity()
            );

            $elapsed = (int) round(microtime(true) * 1000) - $startedAt;

            $order->setExternalOrderId($externalId);
            $order->setStatus(Order::STATUS_PROCESSING);

            $log = $this->buildLog($order, $slug, OrderLog::ACTION_ADD, 200, ['order' => $externalId], null, $elapsed);
            $this->entityManager->persist($log);
            $this->entityManager->flush();

            $this->bus->dispatch(
                new SyncOrderStatusMessage($order->getId()),
                [new DelayStamp(self::FIRST_SYNC_DELAY_MS)]
            );

            $this->browserPush->notifyUser(
                $user->getId(),
                'order',
                'Pedido iniciado',
                sprintf('Seu pedido #%d foi enviado para processamento.', $order->getId()),
                '/order/' . $order->getId(),
            );

            return $this->json([
                'status' => 'created',
                'order_id' => $order->getId(),
                'service' => $service->getName(),
                'quantity' => $quantity,
                'target' => $target,
                'total' => $amountCents / 100,
                'currency' => 'BRL',
                'order_status' => $order->getStatus(),
                'external_order_id' => $externalId,
                'message' => 'Pedido criado, saldo debitado e enviado ao provedor.',
            ], 201);
        } catch (ProviderBusinessException $exception) {
            $elapsed = (int) round(microtime(true) * 1000) - $startedAt;

            $order->setStatus(Order::STATUS_CANCELLED);
            $wallet->credit($amountCents);

            $transaction = $this->buildRefundTransaction($wallet, $order, $amountCents, $exception->getMessage());
            $log = $this->buildLog($order, $slug, OrderLog::ACTION_ADD, null, ['exception' => $exception->getMessage()], $exception->getMessage(), $elapsed);

            $this->entityManager->persist($transaction);
            $this->entityManager->persist($log);
            $this->entityManager->persist($wallet);
            $this->entityManager->flush();

            return $this->json([
                'error' => 'provider_rejected_order',
                'message' => 'Não foi possível processar o pedido: ' . $exception->getMessage(),
                'order_id' => $order->getId(),
                'order_status' => $order->getStatus(),
                'refunded' => $amountCents / 100,
            ], 422);
        } catch (\Throwable $exception) {
            $elapsed = (int) round(microtime(true) * 1000) - $startedAt;

            $this->logger->error('AiController: falha ao enviar pedido ao provider.', [
                'order_id' => $order->getId(),
                'provider' => $slug,
                'error' => $exception->getMessage(),
                'error_type' => $exception::class,
                'elapsed_ms' => $elapsed,
            ]);

            $this->refundViaDbal($order->getId(), $wallet->getId(), $amountCents, $exception->getMessage());

            return $this->json([
                'error' => 'provider_communication_failed',
                'message' => 'Erro ao comunicar com o provedor. Seu saldo foi estornado automaticamente.',
                'order_id' => $order->getId(),
                'refunded' => $amountCents / 100,
            ], 502);
        }
    }

    #[Route('/ai', name: 'ai_chat', methods: ['GET'])]
    public function chat(): Response
    {
        return $this->render('ai/chat.html.twig');
    }

    private function getJsonBody(Request $request): array
    {
        $data = json_decode($request->getContent(), true);

        return is_array($data) ? $data : [];
    }

    private function findService(?string $slug): Service
    {
        if (!$slug) {
            throw new NotFoundHttpException('Informe o serviço desejado.');
        }

        $service = $this->entityManager
            ->getRepository(Service::class)
            ->find(is_numeric($slug) ? (int) $slug : 0);

        if (!$service || !$service->isActive()) {
            throw new NotFoundHttpException('Serviço não encontrado ou indisponível.');
        }

        return $service;
    }

    private function validateQuantity(Service $service, mixed $quantity): int
    {
        $quantity = (int) ($quantity ?? 0);

        if ($quantity < $service->getMinQty() || $quantity > $service->getMaxQty()) {
            throw new \InvalidArgumentException(sprintf(
                'Quantidade inválida. O serviço aceita entre %d e %d.',
                $service->getMinQty(),
                $service->getMaxQty()
            ));
        }

        return $quantity;
    }

    private function validateTarget(mixed $target): string
    {
        $target = trim((string) ($target ?? ''));

        if ($target === '' || !filter_var($target, FILTER_VALIDATE_URL)) {
            throw new \InvalidArgumentException('Informe um link público válido do perfil ou publicação.');
        }

        return $target;
    }

    private function serializeService(Service $service): array
    {
        return [
            'id' => $service->getId(),
            'name' => $service->getName(),
            'category' => $service->getCategory(),
            'description' => $service->getDescription(),
            'min_quantity' => $service->getMinQty(),
            'max_quantity' => $service->getMaxQty(),
            'price_per_1000' => $service->getPricePerThousandCents() / 100,
            'currency' => 'BRL',
        ];
    }

    private function buildRefundTransaction(Wallet $wallet, Order $order, int $amountCents, string $reason): WalletTransaction
    {
        return (new WalletTransaction())
            ->setWallet($wallet)
            ->setType(TransactionType::REFUND)
            ->setAmountCents($amountCents)
            ->setBalanceAfterCents($wallet->getBalanceCents())
            ->setDescription(sprintf(
                'Reembolso automático — pedido IA #%d não enviado ao provider (%s)',
                $order->getId(),
                mb_substr($reason, 0, 150)
            ));
    }

    private function buildLog(Order $order, string $provider, string $action, ?int $httpStatus, ?array $responseBody, ?string $errorMessage, ?int $elapsedMs): OrderLog
    {
        return (new OrderLog())
            ->setOrder($order)
            ->setProvider($provider)
            ->setAction($action)
            ->setHttpStatus($httpStatus)
            ->setResponseBody($responseBody)
            ->setErrorMessage($errorMessage)
            ->setElapsedMs($elapsedMs)
            ->setContext(null)
            ->setRetryCount(0);
    }

    private function refundViaDbal(int $orderId, int $walletId, int $amountCents, string $reason): void
    {
        $connection = $this->entityManager->getConnection();

        try {
            $connection->beginTransaction();

            $connection->executeStatement(
                'UPDATE wallets SET balance_cents = balance_cents + :amount WHERE id = :id',
                ['amount' => $amountCents, 'id' => $walletId]
            );

            $connection->executeStatement(
                "UPDATE orders SET status = 'cancelled', updated_at = NOW() WHERE id = :id",
                ['id' => $orderId]
            );

            $newBalance = (int) $connection->fetchOne(
                'SELECT balance_cents FROM wallets WHERE id = :id',
                ['id' => $walletId]
            );

            $connection->executeStatement(
                'INSERT INTO wallet_transactions (wallet_id, type, amount_cents, balance_after_cents, description, created_at) VALUES (:wallet_id, :type, :amount, :balance_after, :description, NOW())',
                [
                    'wallet_id' => $walletId,
                    'type' => TransactionType::REFUND->value,
                    'amount' => $amountCents,
                    'balance_after' => $newBalance,
                    'description' => sprintf('Reembolso automático — pedido IA #%d não enviado ao provider (%s)', $orderId, mb_substr($reason, 0, 150)),
                ]
            );

            $connection->commit();
        } catch (\Throwable $exception) {
            if ($connection->isTransactionActive()) {
                $connection->rollBack();
            }

            $this->logger->critical('AiController: falha crítica no reembolso via DBAL.', [
                'order_id' => $orderId,
                'error' => $exception->getMessage(),
            ]);
        }
    }
}
