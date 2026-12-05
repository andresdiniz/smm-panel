<?php

declare(strict_types=1);

namespace App\Controller;

use App\Repository\BlogPostRepository;
use App\Repository\ServiceRepository;
use App\Service\PlatformCatalog;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Exception\RouteNotFoundException;

class SitemapController extends AbstractController
{
    /** [route, changefreq, priority] */
    private const STATIC_PAGES = [
        ['home', 'daily', '1.0'],
        ['app_catalog', 'daily', '0.9'],
        ['app_how_it_works', 'monthly', '0.6'],
        ['seo_faq', 'monthly', '0.5'],
        ['seo_about', 'yearly', '0.4'],
        ['seo_contact', 'yearly', '0.4'],
        ['blog_index', 'daily', '0.7'],
        ['app_terms', 'yearly', '0.3'],
        ['privacy', 'yearly', '0.3'],
        ['cookies', 'yearly', '0.2'],
    ];

    #[Route('/sitemap.xml', name: 'app_sitemap', methods: ['GET'])]
    public function index(
        BlogPostRepository $posts,
        ServiceRepository $services,
        PlatformCatalog $platforms,
    ): Response {
        $siteUrl = rtrim((string) $this->getParameter('seo.site_url'), '/');
        $urls = [];

        foreach (self::STATIC_PAGES as [$route, $changefreq, $priority]) {
            try {
                $path = $this->generateUrl($route);
            } catch (RouteNotFoundException) {
                continue;
            }

            $urls[] = [
                'loc' => $siteUrl . $path,
                'changefreq' => $changefreq,
                'priority' => $priority,
            ];
        }

        foreach (array_keys($platforms->available($services->findActiveForPublicCatalog())) as $slug) {
            $urls[] = [
                'loc' => $siteUrl . $this->generateUrl('app_catalog_platform', ['slug' => $slug]),
                'changefreq' => 'weekly',
                'priority' => '0.8',
            ];
        }

        foreach ($posts->findPublishedForSitemap() as $post) {
            $urls[] = [
                'loc' => $siteUrl . $this->generateUrl('blog_show', ['slug' => $post->getSlug()]),
                'lastmod' => $post->getUpdatedAt()->format('Y-m-d'),
                'changefreq' => 'monthly',
                'priority' => '0.6',
            ];
        }

        $response = $this->render('seo/sitemap.xml.twig', [
            'site_url' => $siteUrl,
            'urls' => $urls,
        ]);

        $response->headers->set('Content-Type', 'application/xml; charset=UTF-8');
        $response->setPublic();
        $response->setMaxAge(3600);
        $response->setSharedMaxAge(3600);

        return $response;
    }
}
