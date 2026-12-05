<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\ApiToken;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

class ApiTokenRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, ApiToken::class);
    }

    public function findActiveByHash(string $tokenHash): ?ApiToken
    {
        $token = $this->findOneBy(['tokenHash' => $tokenHash]);

        return $token !== null && !$token->isRevoked() ? $token : null;
    }
}
