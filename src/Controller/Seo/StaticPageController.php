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
        $siteName = (string) $this->getParameter('seo.site_name');
        $siteUrl = (string) $this->getParameter('seo.site_url');

        return $this->render('seo/about.html.twig', [
            'metaTitle' => sprintf('Sobre o %s', $siteName),
            'metaDescription' => sprintf('Conheça o %s, painel para impulsionamento de redes sociais.', $siteName),
            'canonicalUrl' => $siteUrl . '/sobre',
        ]);
    }

    #[Route('/contato', name: 'seo_contact', methods: ['GET'])]
    public function contact(): Response
    {
        $siteName = (string) $this->getParameter('seo.site_name');
        $siteUrl = (string) $this->getParameter('seo.site_url');

        return $this->render('seo/contact.html.twig', [
            'metaTitle' => sprintf('Contato | %s', $siteName),
            'metaDescription' => sprintf('Fale com o suporte do %s para dúvidas sobre pedidos, pagamentos e serviços.', $siteName),
            'canonicalUrl' => $siteUrl . '/contato',
        ]);
    }
}
