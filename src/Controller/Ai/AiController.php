<?php

declare(strict_types=1);

namespace App\Controller\Ai;

use App\Entity\Order;
use App\Entity\Service;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

class AiController extends AbstractController
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager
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

        $service = $this->findService($data['service_slug'] ?? null);
        $quantity = $this->validateQuantity($service, $data['quantity'] ?? null);
        $target = $this->validateTarget($data['target'] ?? null);

        $order = new Order();
        $order->setUser($this->getUser());
        $order->setService($service);
        $order->setQuantity($quantity);
        $order->setTargetUrl($target);
        $order->setAmountCents($service->calculatePriceCents($quantity));
        $order->setStatus(Order::STATUS_PENDING);

        $this->entityManager->persist($order);
        $this->entityManager->flush();

        return $this->json([
            'status' => 'created',
            'order_id' => $order->getId(),
            'service' => $service->getName(),
            'quantity' => $quantity,
            'target' => $target,
            'total' => $order->getAmountCents() / 100,
            'currency' => 'BRL',
            'message' => 'Pedido criado como pendente. Finalize o pagamento na área do cliente.',
        ], 201);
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
            ->findOneBy(['id' => is_numeric($slug) ? (int) $slug : 0]);

        if (!$service) {
            $service = $this->entityManager
                ->getRepository(Service::class)
                ->findOneBy(['name' => $slug]);
        }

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
}
