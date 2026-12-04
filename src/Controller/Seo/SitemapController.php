<?php

namespace App\Controller\Seo;

use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

class SitemapController extends AbstractController
{
    private const BASE_URL = 'https://acheireviews.com.br';

    private const SERVICE_TABLE = 'service';
    private const SERVICE_SLUG_COLUMN = 'slug';
    private const SERVICE_ACTIVE_COLUMN = 'is_active';
    private const SERVICE_UPDATED_COLUMN = 'updated_at';

    public function __construct(
        private readonly Connection $connection
    ) {
    }

    #[Route('/sitemap.xml', name: 'seo_sitemap', methods: ['GET'])]
    public function index(): Response
    {
        $urls = [
            $this->createUrl('/', '1.0', 'daily'),
            $this->createUrl('/servicos', '0.9', 'weekly'),
            $this->createUrl('/blog', '0.7', 'weekly'),
            $this->createUrl('/faq', '0.7', 'monthly'),
            $this->createUrl('/sobre', '0.5', 'monthly'),
            $this->createUrl('/contato', '0.5', 'monthly'),
        ];

        foreach ($this->getServiceUrls() as $serviceUrl) {
            $urls[] = $serviceUrl;
        }

        $response = $this->render('seo/sitemap.xml.twig', [
            'urls' => $urls,
        ]);

        $response->headers->set('Content-Type', 'application/xml; charset=UTF-8');
        $response->headers->set('Cache-Control', 'public, max-age=3600');

        return $response;
    }

    private function getServiceUrls(): array
    {
        $sql = sprintf(
            'SELECT %s AS slug, %s AS updated_at
             FROM %s
             WHERE %s = 1
             ORDER BY %s DESC',
            $this->quoteIdentifier(self::SERVICE_SLUG_COLUMN),
            $this->quoteIdentifier(self::SERVICE_UPDATED_COLUMN),
            $this->quoteIdentifier(self::SERVICE_TABLE),
            $this->quoteIdentifier(self::SERVICE_ACTIVE_COLUMN),
            $this->quoteIdentifier(self::SERVICE_UPDATED_COLUMN)
        );

        try {
            $rows = $this->connection->fetchAllAssociative($sql);
        } catch (\Throwable) {
            return [];
        }

        $urls = [];

        foreach ($rows as $row) {
            if (empty($row['slug'])) {
                continue;
            }

            $urls[] = $this->createUrl(
                '/servico/' . $row['slug'],
                '0.9',
                'weekly',
                $row['updated_at'] ?? null
            );
        }

        return $urls;
    }

    private function createUrl(
        string $path,
        string $priority,
        string $changeFrequency,
        ?string $lastModified = null
    ): array {
        $url = [
            'loc' => self::BASE_URL . $path,
            'priority' => $priority,
            'changefreq' => $changeFrequency,
        ];

        if ($lastModified) {
            $timestamp = strtotime((string) $lastModified);

            if ($timestamp !== false) {
                $url['lastmod'] = date('Y-m-d\TH:i:sP', $timestamp);
            }
        }

        return $url;
    }

    private function quoteIdentifier(string $identifier): string
    {
        return '`' . str_replace('`', '', $identifier) . '`';
    }
}
