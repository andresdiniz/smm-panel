<?php

declare(strict_types=1);

namespace App\Controller\Api;

use App\Entity\ApiToken;
use App\Repository\ApiTokenRepository;
use App\Repository\WalletRepository;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

#[Route('/api/v1/me', name: 'api_v1_me_', methods: ['GET'])]
class ApiMeController extends AbstractController
{
    public function __construct(
        private readonly ApiTokenRepository $apiTokenRepository,
        private readonly WalletRepository $walletRepository,
    ) {}

    public function __invoke(Request $request): JsonResponse
    {
        $token = $this->apiTokenRepository->findActiveByHash(
            ApiToken::hash($this->extractBearerToken($request))
        );

        if (!$token) {
            return $this->json(['error' => 'invalid_api_token'], 401);
        }

        $user = $token->getUser();
        $wallet = $this->walletRepository->findOneByUser($user);
        $balanceCents = $wallet?->getBalanceCents() ?? 0;

        return $this->json([
            'user' => [
                'id' => $user->getId(),
                'email' => $user->getEmail(),
                'name' => $user->getName(),
            ],
            'balance_cents' => $balanceCents,
            'balance' => $balanceCents / 100,
        ]);
    }

    private function extractBearerToken(Request $request): string
    {
        $header = $request->headers->get('Authorization', '');

        return str_starts_with($header, 'Bearer ') ? substr($header, 7) : '';
    }
}
