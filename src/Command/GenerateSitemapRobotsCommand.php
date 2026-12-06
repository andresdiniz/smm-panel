<?php

declare(strict_types=1);

namespace App\Command;

use App\Repository\BlogPostRepository;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpKernel\KernelInterface;

#[AsCommand(
    name: 'app:seo:generate-sitemap-robots',
    description: 'Gera public/sitemap.xml, public/robots.txt e public/.well-known/ard.json uma vez por dia.'
)]
class GenerateSitemapRobotsCommand extends Command
{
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

    private const PRIVATE_PATHS = [
        '/admin',
        '/login',
        '/register',
        '/cadastro',
        '/dashboard',
        '/wallet',
        '/orders',
        '/profile',
        '/support',
        '/affiliate',
        '/reset-password',
        '/api',
        '/webhook',
        '/_profiler',
        '/_wdt',
    ];

    /**
     * Bots de IA generativa liberados (treinamento, busca e acesso sob demanda).
     * Todos recebem as mesmas regras do grupo '*': liberados, exceto rotas privadas.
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
        private readonly Filesystem $filesystem,
        private readonly KernelInterface $kernel,
        #[Autowire('%seo.site_url%')]
        private readonly string $siteUrl,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('dry-run', null, InputOption::VALUE_NONE, 'Mostra o resultado sem gravar arquivos.');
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

            return Command::SUCCESS;
        }

        $this->filesystem->dumpFile($publicDir . '/sitemap.xml', $sitemap);
        $this->filesystem->dumpFile($publicDir . '/robots.txt', $robots);
        $this->filesystem->dumpFile($publicDir . '/.well-known/ard.json', $ard);

        $output->writeln(sprintf(
            '<info>sitemap.xml, robots.txt e ard.json gerados (env: %s).</info>',
            $this->kernel->getEnvironment()
        ));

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

        return $xml . '</urlset>' . "\n";
    }

    private function buildRobots(string $siteUrl): string
    {
        if ($this->kernel->getEnvironment() !== 'prod') {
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

        return json_encode(
            ['specVersion' => '0.91', 'entries' => $entries],
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT
        ) . "\n";
    }
}
