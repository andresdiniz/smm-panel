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
    description: 'Gera public/sitemap.xml (paginas + blog) e public/robots.txt uma vez por dia.'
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

        if ($input->getOption('dry-run')) {
            $output->writeln($robots);
            $output->writeln(sprintf('<info>[dry-run] sitemap com %d bytes.</info>', strlen($sitemap)));

            return Command::SUCCESS;
        }

        $this->filesystem->dumpFile($publicDir . '/sitemap.xml', $sitemap);
        $this->filesystem->dumpFile($publicDir . '/robots.txt', $robots);

        $output->writeln(sprintf(
            '<info>sitemap.xml e robots.txt gerados (env: %s).</info>',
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
            '',
        ]);
    }
}
