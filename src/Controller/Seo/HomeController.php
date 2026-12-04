<?php

namespace App\Controller\Seo;

use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

class HomeController extends AbstractController
{
    #[Route('/', name: 'seo_home', methods: ['GET'])]
    public function index(): Response
    {
        return $this->render('seo/home.html.twig', [
            'metaTitle' => 'Achei Reviews | Painel SMM para redes sociais',
            'metaDescription' => 'Compre seguidores, curtidas, visualizações e engajamento para Instagram, TikTok, YouTube e outras redes sociais.',
            'canonicalUrl' => 'https://acheireviews.com.br/',
        ]);
    }
}
