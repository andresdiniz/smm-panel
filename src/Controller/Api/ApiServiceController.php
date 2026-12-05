<?php

declare(strict_types=1);

namespace App\Controller\Api;

use App\Entity\ApiToken;
use App\Repository\ApiTokenRepository;
use App\Repository\ServiceRepository;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

#[Route('/api/v1/services', name: 'api_v1_services_', methods: ['GET'])]
class ApiServiceController extends AbstractController
{
    public function __construct(
        private readonly ApiTokenRepository $apiTokenRepository,
        private readonly ServiceRepository $serviceRepository,
    ) {}

    public function __invoke(Request $request): JsonResponse
    {
        $token = $this->apiTokenRepository->findActiveByHash(
            ApiToken::hash($this->extractBearerToken($request))
        );

        if (!$token) {
            return $this->json(['error' => 'invalid_api_token'], 401);
        }

        $services = [];

        foreach ($this->serviceRepository->findAll() as $service) {
            if (!$service->isActive()) {
                continue;
            }

            $services[] = [
                'id' => $service->getId(),
                'category' => $service->getCategory(),
                'name' => $service->getName(),
                'description' => $service->getDescription(),
                'price_per_1000_cents' => $service->getPricePerThousandCents(),
                'price_per_1000' => $service->getPricePerThousandCents() / 100,
                'min_quantity' => $service->getMinQty(),
                'max_quantity' => $service->getMaxQty(),
            ];
        }

        return $this->json(['services' => $services]);
    }

    private function extractBearerToken(Request $request): string
    {
        $header = $request->headers->get('Authorization', '');

        return str_starts_with($header, 'Bearer ') ? substr($header, 7) : '';
    }
}
