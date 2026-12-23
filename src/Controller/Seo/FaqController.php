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
                'question' => 'Preciso criar uma conta para fazer um pedido?',
                'answer' => 'Não é obrigatório. Em "Pedir sem login" você escolhe o serviço, paga por Pix e recebe por e-mail um link para definir sua senha e acompanhar o pedido. Para usar saldo na carteira e recarregar por cartão, é preciso entrar ou criar uma conta.',
            ],
            [
                'question' => 'Quanto tempo leva a entrega?',
                'answer' => 'O tempo depende do serviço, da quantidade e da fila de processamento. Depois de criar o pedido, você acompanha o andamento no painel, com as quantidades inicial, entregue e restante.',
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
