<?php

namespace App\Controller\Seo;

use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;

class ServiceController extends AbstractController
{
    private const CATEGORIES = [
        'instagram' => [
            'title' => 'Serviços para Instagram',
            'description' => 'Compre seguidores, curtidas, visualizações de Reels e outros serviços para Instagram.',
        ],
        'tiktok' => [
            'title' => 'Serviços para TikTok',
            'description' => 'Compre seguidores, curtidas e visualizações para TikTok.',
        ],
        'youtube' => [
            'title' => 'Serviços para YouTube',
            'description' => 'Compre visualizações, curtidas e inscritos para YouTube.',
        ],
        'facebook' => [
            'title' => 'Serviços para Facebook',
            'description' => 'Compre curtidas, seguidores e engajamento para Facebook.',
        ],
        'twitter' => [
            'title' => 'Serviços para X (Twitter)',
            'description' => 'Compre seguidores, curtidas e visualizações para X, antigo Twitter.',
        ],
        'x' => [
            'title' => 'Serviços para X (Twitter)',
            'description' => 'Compre seguidores, curtidas e visualizações para X, antigo Twitter.',
        ],
    ];

    private const SERVICES = [
        'seguidores-brasileiros-instagram' => [
            'name' => 'Seguidores Brasileiros para Instagram',
            'platform' => 'instagram',
            'metaTitle' => 'Comprar Seguidores Brasileiros para Instagram | Achei Reviews',
            'metaDescription' => 'Compre seguidores brasileiros para Instagram com entrega gradual, suporte e garantia de reposição.',
            'price' => '19.90',
            'currency' => 'BRL',
        ],
        'curtidas-tiktok' => [
            'name' => 'Curtidas para TikTok',
            'platform' => 'tiktok',
            'metaTitle' => 'Comprar Curtidas para TikTok | Achei Reviews',
            'metaDescription' => 'Aumente o engajamento dos seus vídeos no TikTok com curtidas entregues de forma gradual.',
            'price' => '9.90',
            'currency' => 'BRL',
        ],
    ];

    #[Route('/servicos', name: 'seo_services', methods: ['GET'])]
    public function index(): Response
    {
        return $this->render('seo/services.html.twig', [
            'metaTitle' => 'Serviços para redes sociais | Achei Reviews',
            'metaDescription' => 'Encontre serviços de seguidores, curtidas, visualizações e engajamento para Instagram, TikTok, YouTube e mais.',
            'canonicalUrl' => 'https://acheireviews.com.br/servicos',
            'categories' => self::CATEGORIES,
        ]);
    }

    #[Route('/servicos/{platform}', name: 'seo_service_category', methods: ['GET'])]
    public function category(string $platform): Response
    {
        if (!isset(self::CATEGORIES[$platform])) {
            throw new NotFoundHttpException();
        }

        $category = self::CATEGORIES[$platform];

        return $this->render('seo/service_category.html.twig', [
            'platform' => $platform,
            'metaTitle' => $category['title'] . ' | Achei Reviews',
            'metaDescription' => $category['description'],
            'canonicalUrl' => 'https://acheireviews.com.br/servicos/' . $platform,
            'services' => array_filter(self::SERVICES, static fn(array $service): bool => $service['platform'] === $platform),
        ]);
    }

    #[Route('/servico/{slug}', name: 'seo_service', methods: ['GET'])]
    public function show(string $slug): Response
    {
        $service = self::SERVICES[$slug] ?? null;

        if (!$service) {
            throw new NotFoundHttpException();
        }

        return $this->render('seo/service.html.twig', [
            'service' => $service,
            'slug' => $slug,
            'metaTitle' => $service['metaTitle'],
            'metaDescription' => $service['metaDescription'],
            'canonicalUrl' => 'https://acheireviews.com.br/servico/' . $slug,
            'jsonLd' => $this->buildProductJsonLd($service, $slug),
        ]);
    }

    private function buildProductJsonLd(array $service, string $slug): array
    {
        return [
            '@context' => 'https://schema.org',
            '@type' => 'Product',
            'name' => $service['name'],
            'description' => $service['metaDescription'],
            'brand' => [
                '@type' => 'Brand',
                'name' => 'Achei Reviews',
            ],
            'offers' => [
                '@type' => 'Offer',
                'price' => $service['price'],
                'priceCurrency' => $service['currency'],
                'availability' => 'https://schema.org/InStock',
                'url' => 'https://acheireviews.com.br/servico/' . $slug,
            ],
        ];
    }
}
