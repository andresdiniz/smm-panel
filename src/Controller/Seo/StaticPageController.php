<?php

namespace App\Controller\Seo;

use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

class StaticPageController extends AbstractController
{
    #[Route('/sobre', name: 'seo_about', methods: ['GET'])]
    public function about(): Response
    {
        return $this->render('seo/about.html.twig', [
            'metaTitle' => 'Sobre a Achei Reviews',
            'metaDescription' => 'Conheça a Achei Reviews, painel para impulsionamento de redes sociais.',
            'canonicalUrl' => 'https://acheireviews.com.br/sobre',
        ]);
    }

    #[Route('/contato', name: 'seo_contact', methods: ['GET'])]
    public function contact(): Response
    {
        return $this->render('seo/contact.html.twig', [
            'metaTitle' => 'Contato | Achei Reviews',
            'metaDescription' => 'Fale com o suporte da Achei Reviews para dúvidas sobre pedidos, pagamentos e serviços.',
            'canonicalUrl' => 'https://acheireviews.com.br/contato',
        ]);
    }
}
