<?php

declare(strict_types=1);

namespace App\Command;

use App\Entity\Service;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpKernel\KernelInterface;

#[AsCommand(
    name: 'app:seo:refresh-services',
    description: 'Atualiza o catálogo de IA e o sitemap de serviços a cada hora.'
)]
class RefreshSeoPagesCommand extends Command
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly Filesystem $filesystem,
        private readonly KernelInterface $kernel,
        #[Autowire('%seo.site_name%')]
        private readonly string $siteName,
        #[Autowire('%seo.site_url%')]
        private readonly string $siteUrl,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $services = $this->entityManager
            ->getRepository(Service::class)
            ->findBy(['active' => true], ['id' => 'ASC']);

        $items = [];
        $urls = [];

        foreach ($services as $service) {
            $url = sprintf('%s/servico/%d', $this->siteUrl, $service->getId());
            $price = $service->getPricePerThousandCents() / 100;

            $items[] = [
                'item_id' => 'service-' . $service->getId(),
                'title' => $service->getName(),
                'description' => $service->getDescription() ?: $service->getName(),
                'url' => $url,
                'brand' => $this->siteName,
                'seller_name' => $this->siteName,
                'image_url' => $this->siteUrl . '/assets/images/service-default.jpg',
                'availability' => 'in_stock',
                'price' => [
                    'amount' => $price,
                    'currency' => 'BRL',
                ],
                'category' => $service->getCategory() ?: 'Serviços para redes sociais',
                'min_quantity' => $service->getMinQty(),
                'max_quantity' => $service->getMaxQty(),
                'price_per_1000' => $price,
            ];

            $urls[] = [
                'loc' => $url,
                'lastmod' => (new \DateTimeImmutable())->format('Y-m-d\\TH:i:sP'),
            ];
        }

        $publicDir = $this->kernel->getProjectDir() . '/public';

        $this->filesystem->dumpFile(
            $publicDir . '/ai-catalog.json',
            json_encode([
                'feed_id' => strtolower($this->siteName) . '-services',
                'updated_at' => (new \DateTimeImmutable())->format(\DateTimeInterface::ATOM),
                'items' => $items,
            ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT)
        );

        $xml = "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n";
        $xml .= '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">';

        foreach ($urls as $url) {
            $xml .= '<url><loc>' . htmlspecialchars($url['loc'], ENT_XML1) . '</loc><lastmod>' . $url['lastmod'] . '</lastmod></url>';
        }

        $xml .= '</urlset>';

        $this->filesystem->dumpFile($publicDir . '/sitemap-services.xml', $xml);

        $output->writeln(sprintf('<info>Atualizados %d serviços no catálogo de IA e sitemap.</info>', count($services)));

        return Command::SUCCESS;
    }
}
