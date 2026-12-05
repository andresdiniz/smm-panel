<?php

declare(strict_types=1);

namespace App\Controller\Seo;

use App\Entity\Service;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;

class ServicePageController extends AbstractController
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager
    ) {
    }

    #[Route('/servico/{id}', name: 'seo_service', requirements: ['id' => '\\d+'], methods: ['GET'])]
    public function show(int $id): Response
    {
        $service = $this->entityManager->find(Service::class, $id);

        if (!$service || !$service->isActive()) {
            throw new NotFoundHttpException('Serviço não encontrado.');
        }

        return $this->render('seo/service.html.twig', [
            'service' => $service,
        ]);
    }

    #[Route('/sitemap-services.xml', name: 'seo_service_sitemap', methods: ['GET'])]
    public function sitemap(): Response
    {
        $siteUrl = (string) $this->getParameter('seo.site_url');

        $services = $this->entityManager
            ->getRepository(Service::class)
            ->findBy(['active' => true], ['id' => 'ASC']);

        $urls = array_map(fn(Service $service): string => sprintf(
            '%s/servico/%d',
            $siteUrl,
            $service->getId()
        ), $services);

        $xml = "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n";
        $xml .= '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">';

        foreach ($urls as $url) {
            $xml .= '<url><loc>' . htmlspecialchars($url, ENT_XML1) . '</loc><lastmod>' . (new \DateTimeImmutable())->format('Y-m-d\\TH:i:sP') . '</lastmod></url>';
        }

        $xml .= '</urlset>';

        $response = new Response($xml, 200, ['Content-Type' => 'application/xml; charset=UTF-8']);
        $response->setPublic();
        $response->setMaxAge(3600);

        return $response;
    }
}
