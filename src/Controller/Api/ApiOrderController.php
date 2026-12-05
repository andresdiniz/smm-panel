<?php

declare(strict_types=1);

namespace App\Controller\Api;

use App\Entity\ApiToken;
use App\Entity\Order;
use App\Entity\User;
use App\Message\Order\SyncOrderStatusMessage;
use App\Repository\ApiTokenRepository;
use App\Repository\ServiceRepository;
use App\Repository\WalletRepository;
use App\Smm\Exception\ProviderBusinessException;
use App\Smm\SmmProviderRegistry;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DelayStamp;
use Symfony\Component\Routing\Attribute\Route;

#[Route('/api/v1/orders', name: 'api_v1_orders_')]
class ApiOrderController extends AbstractController
{
    public function __construct(
        private readonly ApiTokenRepository $apiTokenRepository,
        private readonly ServiceRepository $serviceRepository,
        private readonly WalletRepository $walletRepository,
        private readonly EntityManagerInterface $em,
        private readonly MessageBusInterface $bus,
        private readonly SmmProviderRegistry $registry,
    ) {}

    #[Route('/quote', name: 'quote', methods: ['POST'])]
    public function quote(Request $request): JsonResponse
    {
        $user = $this->authenticate($request);

        if ($user instanceof JsonResponse) {
            return $user;
        }

        $data = $this->jsonRequest($request);
        $service = $this->serviceRepository->find((int) ($data['service_id'] ?? 0));

        if (!$service || !$service->isActive()) {
            return $this->json(['error' => 'service_not_found_or_inactive'], 404);
        }

        $quantity = (int) ($data['quantity'] ?? 0);

        if ($quantity < $service->getMinQty() || $quantity > $service->getMaxQty()) {
            return $this->json([
                'error' => 'invalid_quantity',
                'min' => $service->getMinQty(),
                'max' => $service->getMaxQty(),
            ], 422);
        }

        $amountCents = $service->calculatePriceCents($quantity);
        $wallet = $this->walletRepository->findOneByUser($user);
        $balanceCents = $wallet?->getBalanceCents() ?? 0;

        return $this->json([
            'service_id' => $service->getId(),
            'quantity' => $quantity,
            'amount_cents' => $amountCents,
            'amount' => $amountCents / 100,
            'balance_cents' => $balanceCents,
            'sufficient_balance' => $balanceCents >= $amountCents,
            'requires_confirmation' => true,
        ]);
    }

    #[Route('', name: 'create', methods: ['POST'])]
    public function create(Request $request): JsonResponse
    {
        $user = $this->authenticate($request);

        if ($user instanceof JsonResponse) {
            return $user;
        }

        $data = $this->jsonRequest($request);
        $service = $this->serviceRepository->find((int) ($data['service_id'] ?? 0));
        $targetUrl = trim((string) ($data['link'] ?? ''));
        $quantity = (int) ($data['quantity'] ?? 0);

        if (!$targetUrl || !filter_var($targetUrl, FILTER_VALIDATE_URL)) {
            return $this->json(['error' => 'invalid_link'], 422);
        }

        if (!$service || !$service->isActive()) {
            return $this->json(['error' => 'service_not_found_or_inactive'], 404);
        }

        if ($quantity < $service->getMinQty() || $quantity > $service->getMaxQty()) {
            return $this->json([
                'error' => 'invalid_quantity',
                'min' => $service->getMinQty(),
                'max' => $service->getMaxQty(),
            ], 422);
        }

        $slug = $service->getProviderSlug();

        if (!$slug || !$this->registry->has($slug)) {
            return $this->json(['error' => 'provider_unavailable'], 503);
        }

        $amountCents = $service->calculatePriceCents($quantity);
        $wallet = $this->walletRepository->findOneByUser($user);

        if (!$wallet || $wallet->getBalanceCents() < $amountCents) {
            return $this->json(['error' => 'insufficient_balance'], 402);
        }

        $order = new Order();
        $order->setUser($user);
        $order->setService($service);
        $order->setQuantity($quantity);
        $order->setTargetUrl($targetUrl);
        $order->setAmountCents($amountCents);
        $order->setStatus(Order::STATUS_PENDING);

        try {
            $this->em->wrapInTransaction(function () use ($wallet, $amountCents, $order): void {
                $this->em->refresh($wallet, LockMode::PESSIMISTIC_WRITE);

                if ($wallet->getBalanceCents() < $amountCents) {
                    throw new \DomainException('insufficient_balance');
                }

                $wallet->debit($amountCents);
                $this->em->persist($order);
                $this->em->persist($wallet);
            });
        } catch (\DomainException) {
            return $this->json(['error' => 'insufficient_balance'], 402);
        }

        $provider = $this->registry->get($slug);

        try {
            $externalId = $provider->addOrder(
                $service->getExternalServiceId(),
                $order->getTargetUrl(),
                $order->getQuantity()
            );

            $order->setExternalOrderId($externalId);
            $order->setStatus(Order::STATUS_PROCESSING);
            $this->em->flush();

            $this->bus->dispatch(
                new SyncOrderStatusMessage($order->getId()),
                [new DelayStamp(120000)]
            );

            return $this->json([
                'order_id' => $order->getId(),
                'status' => $order->getStatus(),
                'external_order_id' => $externalId,
            ], 201);
        } catch (ProviderBusinessException $e) {
            $order->setStatus(Order::STATUS_CANCELLED);
            $wallet->credit($amountCents);
            $this->em->flush();

            return $this->json([
                'error' => 'provider_rejected_order',
                'message' => $e->getMessage(),
            ], 422);
        } catch (\Throwable) {
            $this->em->clear();

            return $this->json(['error' => 'provider_communication_failed'], 502);
        }
    }

    #[Route('/{id}', name: 'show', methods: ['GET'], requirements: ['id' => '\\d+'])]
    public function show(Request $request, int $id): JsonResponse
    {
        $user = $this->authenticate($request);

        if ($user instanceof JsonResponse) {
            return $user;
        }

        $order = $this->em->find(Order::class, $id);

        if (!$order || $order->getUser()->getId() !== $user->getId()) {
            return $this->json(['error' => 'order_not_found'], 404);
        }

        return $this->json([
            'id' => $order->getId(),
            'status' => $order->getStatus(),
            'quantity' => $order->getQuantity(),
            'target_url' => $order->getTargetUrl(),
            'amount_cents' => $order->getAmountCents(),
            'external_order_id' => $order->getExternalOrderId(),
        ]);
    }

    private function authenticate(Request $request): User|JsonResponse
    {
        $header = $request->headers->get('Authorization', '');
        $plainToken = str_starts_with($header, 'Bearer ') ? substr($header, 7) : '';

        if ($plainToken === '') {
            return $this->json(['error' => 'missing_api_token'], 401);
        }

        $token = $this->apiTokenRepository->findActiveByHash(ApiToken::hash($plainToken));

        if (!$token) {
            return $this->json(['error' => 'invalid_api_token'], 401);
        }

        $token->markUsed();
        $this->em->flush();

        return $token->getUser();
    }

    private function jsonRequest(Request $request): array
    {
        $data = json_decode($request->getContent(), true);

        return is_array($data) ? $data : [];
    }
}
