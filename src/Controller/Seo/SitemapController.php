<?php

namespace App\Controller\Seo;

use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

class SitemapController extends AbstractController
{
    #[Route('/sitemap.xml', name: 'seo_sitemap', methods: ['GET'])]
    public function index(): Response
    {
        $urls = [
            ['loc' => 'https://acheireviews.com.br/', 'priority' => '1.0'],
            ['loc' => 'https://acheireviews.com.br/servicos', 'priority' => '0.9'],
            ['loc' => 'https://acheireviews.com.br/servicos/instagram', 'priority' => '0.8'],
            ['loc' => 'https://acheireviews.com.br/servicos/tiktok', 'priority' => '0.8'],
            ['loc' => 'https://acheireviews.com.br/servico/seguidores-brasileiros-instagram', 'priority' => '0.9'],
            ['loc' => 'https://acheireviews.com.br/servico/curtidas-tiktok', 'priority' => '0.9'],
            ['loc' => 'https://acheireviews.com.br/blog', 'priority' => '0.7'],
            ['loc' => 'https://acheireviews.com.br/faq', 'priority' => '0.7'],
            ['loc' => 'https://acheireviews.com.br/sobre', 'priority' => '0.5'],
            ['loc' => 'https://acheireviews.com.br/contato', 'priority' => '0.5'],
        ];

        $response = $this->render('seo/sitemap.xml.twig', ['urls' => $urls]);
        $response->headers->set('Content-Type', 'application/xml');

        return $response;
    }
}
