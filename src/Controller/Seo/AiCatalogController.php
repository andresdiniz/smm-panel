<?php

declare(strict_types=1);

namespace App\Controller\Seo;

use App\Entity\Service;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;

class AiCatalogController extends AbstractController
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager
    ) {
    }

    #[Route('/ai-catalog.json', name: 'seo_ai_catalog', methods: ['GET'])]
    public function index(): JsonResponse
    {
        $siteName = (string) $this->getParameter('seo.site_name');
        $siteUrl = (string) $this->getParameter('seo.site_url');

        $services = $this->entityManager
            ->getRepository(Service::class)
            ->findBy(['active' => true], ['id' => 'ASC']);

        $items = array_map(fn(Service $service): array => [
            'item_id' => 'service-' . $service->getId(),
            'title' => $service->getName(),
            'description' => $service->getDescription() ?: $service->getName(),
            'url' => $siteUrl . '/servico/' . $service->getId(),
            'brand' => $siteName,
            'seller_name' => $siteName,
            'image_url' => $siteUrl . '/assets/images/service-default.jpg',
            'availability' => 'in_stock',
            'price' => [
                'amount' => $service->getPricePerThousandCents() / 100,
                'currency' => 'BRL',
            ],
            'category' => $service->getCategory() ?: 'Serviços para redes sociais',
            'min_quantity' => $service->getMinQty(),
            'max_quantity' => $service->getMaxQty(),
            'price_per_1000' => $service->getPricePerThousandCents() / 100,
        ], $services);

        $response = $this->json([
            'feed_id' => strtolower($siteName) . '-services',
            'updated_at' => (new \DateTimeImmutable())->format(\DateTimeInterface::ATOM),
            'items' => $items,
        ]);

        $response->headers->set('Content-Type', 'application/json; charset=utf-8');
        $response->headers->set('Cache-Control', 'public, max-age=3600');

        return $response;
    }
}
