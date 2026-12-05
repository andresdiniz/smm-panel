<?php

declare(strict_types=1);

namespace App\Controller\Seo;

use App\Entity\Service;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;

class ProductFeedController extends AbstractController
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager
    ) {
    }

    #[Route('/feed/products.json', name: 'seo_product_feed', methods: ['GET'])]
    public function index(): JsonResponse
    {
        $siteName = (string) $this->getParameter('seo.site_name');
        $siteUrl = (string) $this->getParameter('seo.site_url');

        $services = $this->entityManager
            ->getRepository(Service::class)
            ->findBy(['active' => true], ['name' => 'ASC']);

        $products = array_map(fn(Service $service): array => [
            'id' => (string) $service->getId(),
            'title' => $service->getName(),
            'description' => $service->getDescription() ?? $service->getName(),
            'url' => $siteUrl . '/servico/' . $service->getId(),
            'price' => $service->getPricePerThousandCents() / 100,
            'currency' => 'BRL',
            'availability' => 'in_stock',
            'brand' => $siteName,
            'category' => $service->getCategory() ?? 'Serviços para redes sociais',
        ], $services);

        $response = $this->json(['products' => $products]);
        $response->headers->set('Cache-Control', 'public, max-age=900');

        return $response;
    }
}
