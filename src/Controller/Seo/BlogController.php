<?php

namespace App\Controller\Seo;

use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;

class BlogController extends AbstractController
{
    private const POSTS = [
        'como-comprar-seguidores-instagram-com-seguranca' => [
            'title' => 'Como comprar seguidores no Instagram com segurança',
            'description' => 'Aprenda a escolher um painel seguro, evitar senhas e entender prazos e garantias.',
            'content' => 'Para comprar seguidores no Instagram com segurança, escolha um painel que não solicite senha, ofereça entrega gradual e tenha política clara de suporte.',
        ],
    ];

    #[Route('/blog', name: 'seo_blog', methods: ['GET'])]
    public function index(): Response
    {
        return $this->render('seo/blog.html.twig', [
            'metaTitle' => 'Blog Achei Reviews | Dicas de redes sociais e SMM',
            'metaDescription' => 'Dicas sobre Instagram, TikTok, YouTube, engajamento e uso seguro de painéis SMM.',
            'canonicalUrl' => 'https://acheireviews.com.br/blog',
            'posts' => self::POSTS,
        ]);
    }

    #[Route('/blog/{slug}', name: 'seo_blog_post', methods: ['GET'])]
    public function show(string $slug): Response
    {
        $post = self::POSTS[$slug] ?? null;

        if (!$post) {
            throw new NotFoundHttpException();
        }

        return $this->render('seo/blog_post.html.twig', [
            'post' => $post,
            'metaTitle' => $post['title'],
            'metaDescription' => $post['description'],
            'canonicalUrl' => 'https://acheireviews.com.br/blog/' . $slug,
        ]);
    }
}
