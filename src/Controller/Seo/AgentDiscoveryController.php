<?php

declare(strict_types=1);

namespace App\Controller\Seo;

use App\Entity\Service;
use App\Mcp\McpServer;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Descoberta para agentes de IA: server card do MCP, AI Catalog e, de reserva,
 * o sitemap de servicos (o arquivo estatico gerado pelo comando tem prioridade).
 */
final class AgentDiscoveryController extends AbstractController
{
    private const JSON_FLAGS = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT | JSON_INVALID_UTF8_SUBSTITUTE;

    public function __construct(
        private readonly EntityManagerInterface $em,
        #[Autowire('%seo.site_url%')]
        private readonly string $siteUrl,
    ) {
    }

    #[Route('/mcp/server-card', name: 'mcp_server_card', methods: ['GET', 'HEAD', 'OPTIONS'])]
    #[Route('/.well-known/mcp/server-card.json', name: 'mcp_server_card_well_known', methods: ['GET', 'HEAD', 'OPTIONS'])]
    public function serverCard(Request $request): Response
    {
        $site = rtrim($this->siteUrl, '/');

        return $this->document($request, [
            '$schema' => 'https://static.modelcontextprotocol.io/schemas/v1/server-card.schema.json',
            'name' => 'br.com.acheireviews/pulsesmm',
            'title' => 'PulseSMM',
            'description' => 'Painel brasileiro de servicos para redes sociais. Cria conta, faz login, adiciona saldo via Pix e realiza pedidos de seguidores, curtidas e visualizacoes.',
            'version' => McpServer::VERSION,
            'websiteUrl' => $site,
            'remotes' => [[
                'type' => 'streamable-http',
                'url' => $site . '/mcp',
                'supportedProtocolVersions' => McpServer::SUPPORTED_VERSIONS,
                'headers' => [[
                    'name' => 'Authorization',
                    'description' => 'Bearer <api_token>. Opcional: list_services, register_account e login funcionam sem token; as demais ferramentas aceitam o token tambem no argumento api_token.',
                    'isRequired' => false,
                    'isSecret' => true,
                ]],
            ]],
        ], 'application/mcp-server-card+json');
    }

    #[Route('/.well-known/ai-catalog.json', name: 'ai_catalog_well_known', methods: ['GET', 'HEAD', 'OPTIONS'])]
    public function aiCatalog(Request $request): Response
    {
        $site = rtrim($this->siteUrl, '/');
        $host = (string) parse_url($site, PHP_URL_HOST);

        return $this->document($request, [
            'specVersion' => '1.0',
            'entries' => [[
                'identifier' => sprintf('urn:air:%s:mcp:pulsesmm', $host),
                'displayName' => 'Servidor MCP do PulseSMM',
                'type' => 'application/mcp-server-card+json',
                'url' => $site . '/mcp/server-card',
                'description' => 'Cria conta, faz login, adiciona saldo via Pix e realiza pedidos de servicos para redes sociais.',
            ]],
        ], 'application/ai-catalog+json');
    }

    #[Route('/sitemap-services.xml', name: 'seo_sitemap_services', methods: ['GET'])]
    public function sitemapServices(): Response
    {
        $site = rtrim($this->siteUrl, '/');
        $xml = '<?xml version="1.0" encoding="UTF-8"?>' . "\n" . '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">';

        foreach ($this->em->getRepository(Service::class)->findBy(['active' => true], ['id' => 'ASC']) as $service) {
            $xml .= '<url><loc>' . htmlspecialchars(sprintf('%s/servico/%d', $site, $service->getId()), ENT_XML1) . '</loc></url>';
        }

        $response = new Response($xml . '</urlset>' . "\n", 200, ['Content-Type' => 'application/xml; charset=UTF-8']);
        $response->setPublic();
        $response->setMaxAge(3600);

        return $response;
    }

    /**
     * @param array<string, mixed> $document
     */
    private function document(Request $request, array $document, string $contentType): Response
    {
        if ($request->isMethod('OPTIONS')) {
            $response = new Response('', 204);
        } else {
            $body = json_encode($document, self::JSON_FLAGS) . "\n";
            $response = new Response($body, 200, ['Content-Type' => $contentType . '; charset=utf-8']);
            $response->setEtag(md5($body));
            $response->setPublic();
            $response->setMaxAge(3600);
            $response->isNotModified($request);
        }

        $response->headers->set('Access-Control-Allow-Origin', '*');
        $response->headers->set('Access-Control-Allow-Methods', 'GET, HEAD, OPTIONS');
        $response->headers->set('Access-Control-Allow-Headers', 'Content-Type, If-None-Match');
        $response->headers->set('Access-Control-Expose-Headers', 'ETag');

        return $response;
    }
}
