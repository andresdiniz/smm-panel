<?php

namespace App\Controller\Seo;

use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

class FaqController extends AbstractController
{
    #[Route('/faq', name: 'seo_faq', methods: ['GET'])]
    public function index(): Response
    {
        $siteName = (string) $this->getParameter('seo.site_name');
        $siteUrl = (string) $this->getParameter('seo.site_url');

        $questions = [
            [
                'question' => sprintf('O %s é seguro?', $siteName),
                'answer' => 'Sim. O painel não solicita senha das redes sociais e processa pedidos por serviços selecionados na plataforma.',
            ],
            [
                'question' => 'Quanto tempo leva a entrega?',
                'answer' => 'O tempo depende do serviço, da quantidade e da fila de processamento. Cada página de serviço informa o prazo estimado.',
            ],
            [
                'question' => 'Preciso informar minha senha?',
                'answer' => 'Não. Para a maioria dos serviços, basta informar o link ou o @ do perfil público.',
            ],
        ];

        return $this->render('seo/faq.html.twig', [
            'metaTitle' => sprintf('Perguntas frequentes | %s', $siteName),
            'metaDescription' => sprintf('Dúvidas sobre segurança, entrega, pagamento e uso do painel %s.', $siteName),
            'canonicalUrl' => $siteUrl . '/faq',
            'questions' => $questions,
            'jsonLd' => $this->buildFaqJsonLd($questions),
        ]);
    }

    private function buildFaqJsonLd(array $questions): array
    {
        return [
            '@context' => 'https://schema.org',
            '@type' => 'FAQPage',
            'mainEntity' => array_map(static fn(array $item): array => [
                '@type' => 'Question',
                'name' => $item['question'],
                'acceptedAnswer' => [
                    '@type' => 'Answer',
                    'text' => $item['answer'],
                ],
            ], $questions),
        ];
    }
}
