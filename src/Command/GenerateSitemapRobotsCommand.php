<?php

declare(strict_types=1);

namespace App\Command;

use App\Entity\Service;
use App\Repository\BlogPostRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpKernel\KernelInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

#[AsCommand(
    name: 'app:seo:generate-sitemap-robots',
    description: 'Gera sitemap.xml, robots.txt e ard.json e avisa os buscadores via IndexNow (uma vez por dia).'
)]
class GenerateSitemapRobotsCommand extends Command
{
    private const INDEXNOW_ENDPOINT = 'https://api.indexnow.org/indexnow';
    private const INDEXNOW_BATCH = 10000;

    private const STATIC_PAGES = [
        '/',
        '/servicos',
        '/como-funciona',
        '/blog',
        '/faq',
        '/sobre',
        '/contato',
        '/termos',
        '/politica-de-privacidade',
    ];

    /**
     * Único caminho bloqueado para os robôs: a área administrativa.
     * Todo o resto do site fica aberto para buscadores e bots de IA.
     */
    private const PRIVATE_PATHS = [
        '/admin',
    ];

    /**
     * Bots de IA generativa liberados (treinamento, busca e acesso sob demanda).
     * Todos recebem as mesmas regras do grupo '*': liberados, exceto /admin.
     */
    private const AI_BOTS = [
        'GPTBot',
        'OAI-SearchBot',
        'ChatGPT-User',
        'ClaudeBot',
        'Claude-SearchBot',
        'Claude-User',
        'PerplexityBot',
        'Perplexity-User',
        'Google-Extended',
        'Applebot-Extended',
        'CCBot',
        'Amazonbot',
        'Meta-ExternalAgent',
        'DuckAssistBot',
        'cohere-ai',
        'MistralAI-User',
    ];

    /**
     * Ferramentas expostas pelo servidor MCP (/mcp), listadas no manifesto ARD.
     */
    private const MCP_TOOLS = [
        'list_services',
        'register_account',
        'login',
        'get_balance',
        'add_balance',
        'check_deposit',
        'quote_order',
        'create_order',
        'get_order',
    ];

    /**
     * Entradas do manifesto ARD: [namespace, nome, path, titulo, descricao, consultas].
     */
    private const ARD_PAGES = [
        ['site', 'home', '/', 'Página inicial', 'Apresenta o catálogo público de serviços para redes sociais, preços por 1.000 unidades e área do cliente.', ['O que é este painel?', 'Quais serviços estão disponíveis?']],
        ['catalog', 'services', '/servicos', 'Catálogo público de serviços', 'Lista pública de serviços disponíveis, com preço por 1.000 unidades, quantidade mínima e quantidade máxima.', ['Quais serviços estão disponíveis?', 'Quanto custa cada serviço?', 'Quais são os limites de quantidade?']],
        ['help', 'how-it-works', '/como-funciona', 'Como funciona', 'Explica como consultar o catálogo, criar uma conta, enviar um pedido e acompanhar o status na área do cliente.', ['Como faço um pedido?', 'Como acompanho meu pedido?']],
        ['content', 'blog', '/blog', 'Blog', 'Artigos sobre redes sociais, algoritmos de feed e marketing digital.', ['Como funciona o algoritmo das redes sociais?']],
        ['help', 'faq', '/faq', 'Perguntas frequentes', 'Respostas às dúvidas mais comuns sobre serviços, pedidos e pagamentos.', ['Quais são as dúvidas mais comuns?']],
        ['legal', 'terms', '/termos', 'Termos de Uso', 'Regras de uso da plataforma, incluindo conta, pedidos, carteira, uso aceitável, suspensão e limitação de responsabilidade.', ['Quais são os termos de uso?', 'Como funciona a carteira?']],
        ['legal', 'privacy', '/politica-de-privacidade', 'Política de Privacidade', 'Explica como a plataforma coleta, utiliza, armazena e protege informações dos usuários.', ['Quais dados são coletados?', 'Como funciona a privacidade?']],
    ];

    public function __construct(
        private readonly BlogPostRepository $posts,
        private readonly EntityManagerInterface $entityManager,
        private readonly HttpClientInterface $httpClient,
        private readonly Filesystem $filesystem,
        private readonly KernelInterface $kernel,
        #[Autowire('%seo.site_url%')]
        private readonly string $siteUrl,
        #[Autowire('%kernel.secret%')]
        private readonly string $appSecret,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Mostra o resultado sem gravar arquivos nem enviar ao IndexNow.')
            ->addOption('no-indexnow', null, InputOption::VALUE_NONE, 'Gera os arquivos mas não envia URLs ao IndexNow.');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $siteUrl = rtrim($this->siteUrl, '/');
        $publicDir = $this->kernel->getProjectDir() . '/public';

        $sitemap = $this->buildSitemap($siteUrl);
        $robots = $this->buildRobots($siteUrl);
        $ard = $this->buildArd($siteUrl);

        if ($input->getOption('dry-run')) {
            $output->writeln($robots);
            $output->writeln($ard);
            $output->writeln(sprintf('<info>[dry-run] sitemap com %d bytes.</info>', strlen($sitemap)));
            $output->writeln(sprintf('<info>[dry-run] IndexNow: %d URLs pendentes de envio.</info>', count($this->pendingUrls($siteUrl))));

            return Command::SUCCESS;
        }

        $this->filesystem->dumpFile($publicDir . '/sitemap.xml', $sitemap);
        $this->filesystem->dumpFile($publicDir . '/robots.txt', $robots);
        $this->filesystem->dumpFile($publicDir . '/.well-known/ard.json', $ard);

        $output->writeln(sprintf(
            '<info>sitemap.xml, robots.txt e ard.json gerados (env: %s).</info>',
            $this->kernel->getEnvironment()
        ));

        if (!$input->getOption('no-indexnow') && $this->kernel->getEnvironment() === 'prod') {
            $output->writeln($this->submitIndexNow($siteUrl, $publicDir));
        }

        return Command::SUCCESS;
    }

    private function buildSitemap(string $siteUrl): string
    {
        $xml = '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
        $xml .= '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">';

        foreach (self::STATIC_PAGES as $path) {
            $xml .= '<url><loc>' . htmlspecialchars($siteUrl . $path, ENT_XML1) . '</loc></url>';
        }

        foreach ($this->posts->findPublishedForSitemap() as $post) {
            $slug = $post->getSlug();
            if (!$slug) {
                continue;
            }

            $loc = $siteUrl . '/blog/' . rawurlencode($slug);
            $xml .= '<url><loc>' . htmlspecialchars($loc, ENT_XML1) . '</loc>';
            if ($post->getUpdatedAt()) {
                $xml .= '<lastmod>' . $post->getUpdatedAt()->format('Y-m-d') . '</lastmod>';
            }
            $xml .= '</url>';
        }

        // Páginas dos serviços ativos (as mesmas de /sitemap-services.xml).
        $services = $this->entityManager->getRepository(Service::class)->findBy(['active' => true], ['id' => 'ASC']);
        foreach ($services as $service) {
            $loc = sprintf('%s/servico/%d', $siteUrl, $service->getId());
            $xml .= '<url><loc>' . htmlspecialchars($loc, ENT_XML1) . '</loc></url>';
        }

        return $xml . '</urlset>' . "\n";
    }

    private function buildRobots(string $siteUrl): string
    {
        // Bloqueio total só quando o site aponta para um host local (desenvolvimento).
        // Não depende do ambiente do Symfony: o agendador pode rodar fora de 'prod'
        // e isso bloqueava o site inteiro em produção.
        if ($this->isLocalSite($siteUrl)) {
            return "User-agent: *\nDisallow: /\n";
        }

        $agents = implode("\n", array_map(
            static fn (string $agent): string => 'User-agent: ' . $agent,
            ['*', ...self::AI_BOTS]
        ));

        $private = implode("\n", array_map(
            static fn (string $path): string => 'Disallow: ' . $path,
            self::PRIVATE_PATHS
        ));

        return implode("\n", [
            $agents,
            $private,
            'Allow: /',
            '',
            'Sitemap: ' . $siteUrl . '/sitemap.xml',
            'Sitemap: ' . $siteUrl . '/sitemap-services.xml',
            'Agentmap: ' . $siteUrl . '/.well-known/ard.json',
            '',
        ]);
    }

    private function isLocalSite(string $siteUrl): bool
    {
        $host = strtolower((string) parse_url($siteUrl, PHP_URL_HOST));

        return $host === ''
            || $host === 'localhost'
            || $host === '127.0.0.1'
            || $host === '::1'
            || str_ends_with($host, '.local')
            || str_ends_with($host, '.localhost')
            || str_ends_with($host, '.test');
    }

    private function buildArd(string $siteUrl): string
    {
        $host = (string) parse_url($siteUrl, PHP_URL_HOST);
        $entries = [];

        foreach (self::ARD_PAGES as [$namespace, $name, $path, $title, $description, $queries]) {
            $entries[] = [
                'identifier' => sprintf('urn:air:%s:%s:%s', $host, $namespace, $name),
                'displayName' => $title,
                'type' => 'text/html',
                'url' => $siteUrl . $path,
                'description' => $description,
                'representativeQueries' => $queries,
            ];
        }

        $entries[] = [
            'identifier' => sprintf('urn:air:%s:catalog:ai-catalog', $host),
            'displayName' => 'Catálogo de serviços para IA',
            'type' => 'application/ai-catalog+json',
            'url' => $siteUrl . '/ai-catalog.json',
            'description' => 'Catálogo em JSON dos serviços ativos, com preço por 1.000 unidades e limites de quantidade, atualizado a cada hora.',
            'representativeQueries' => ['Quais serviços existem e quanto custam?'],
        ];

        $entries[] = [
            'identifier' => sprintf('urn:air:%s:mcp:pulsesmm', $host),
            'displayName' => 'Servidor MCP do PulseSMM',
            'type' => 'application/mcp-server-card+json',
            'url' => $siteUrl . '/mcp/server-card',
            'capabilities' => self::MCP_TOOLS,
            'description' => 'Servidor MCP para criar conta, fazer login, adicionar saldo via Pix e realizar pedidos de seguidores, curtidas e visualizações.',
            'representativeQueries' => [
                'Quero criar uma conta e comprar seguidores',
                'Como adicionar saldo por Pix?',
                'Quanto custam 1000 curtidas?',
                'Consultar o status do meu pedido',
            ],
        ];

        return json_encode(
            ['specVersion' => '0.91', 'entries' => $entries],
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT
        ) . "\n";
    }

    private function indexNowKey(): string
    {
        return substr(hash('sha256', $this->appSecret . '|indexnow'), 0, 32);
    }

    private function indexNowStatePath(): string
    {
        return $this->kernel->getProjectDir() . '/var/seo/indexnow.json';
    }

    /**
     * @return array<string, string> url => assinatura enviada por último
     */
    private function loadIndexNowState(): array
    {
        $path = $this->indexNowStatePath();
        if (!is_file($path)) {
            return [];
        }

        $data = json_decode((string) file_get_contents($path), true);

        return is_array($data) ? $data : [];
    }

    /**
     * @return array<string, string> url => assinatura (muda quando a página muda)
     */
    private function collectUrls(string $siteUrl): array
    {
        $urls = [];

        foreach (self::STATIC_PAGES as $path) {
            $urls[$siteUrl . $path] = 'static';
        }

        foreach ($this->posts->findPublishedForSitemap() as $post) {
            $slug = $post->getSlug();
            if (!$slug) {
                continue;
            }

            $urls[$siteUrl . '/blog/' . rawurlencode($slug)] = $post->getUpdatedAt()
                ? $post->getUpdatedAt()->format('Y-m-d\TH:i:s')
                : 'post';
        }

        $services = $this->entityManager->getRepository(Service::class)->findBy(['active' => true], ['id' => 'ASC']);
        foreach ($services as $service) {
            $urls[sprintf('%s/servico/%d', $siteUrl, $service->getId())] = 'service';
        }

        return $urls;
    }

    /**
     * @return array<string, string> somente URLs novas ou alteradas desde o último envio
     */
    private function pendingUrls(string $siteUrl): array
    {
        $state = $this->loadIndexNowState();

        return array_filter(
            $this->collectUrls($siteUrl),
            static fn (string $signature, string $url): bool => ($state[$url] ?? null) !== $signature,
            ARRAY_FILTER_USE_BOTH
        );
    }

    private function submitIndexNow(string $siteUrl, string $publicDir): string
    {
        $pending = $this->pendingUrls($siteUrl);
        if ($pending === []) {
            return '<info>IndexNow: nenhuma URL nova ou alterada.</info>';
        }

        $key = $this->indexNowKey();
        $this->filesystem->dumpFile($publicDir . '/' . $key . '.txt', $key);

        $host = (string) parse_url($siteUrl, PHP_URL_HOST);
        $state = $this->loadIndexNowState();
        $sent = 0;

        foreach (array_chunk($pending, self::INDEXNOW_BATCH, true) as $chunk) {
            try {
                $status = $this->httpClient->request('POST', self::INDEXNOW_ENDPOINT, [
                    'json' => [
                        'host' => $host,
                        'key' => $key,
                        'keyLocation' => $siteUrl . '/' . $key . '.txt',
                        'urlList' => array_keys($chunk),
                    ],
                    'timeout' => 15,
                ])->getStatusCode();
            } catch (\Throwable $e) {
                return sprintf('<comment>IndexNow: falha de rede (%s). Tenta de novo amanhã.</comment>', $e->getMessage());
            }

            if ($status !== 200 && $status !== 202) {
                return sprintf('<comment>IndexNow: resposta HTTP %d. Tenta de novo amanhã.</comment>', $status);
            }

            $state = array_merge($state, $chunk);
            $sent += count($chunk);
            $this->filesystem->dumpFile(
                $this->indexNowStatePath(),
                json_encode($state, JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT)
            );
        }

        return sprintf('<info>IndexNow: %d URLs enviadas.</info>', $sent);
    }
}
