<?php

declare(strict_types=1);

namespace App\Controller;

use App\Repository\ServiceRepository;
use App\Service\PlatformCatalog;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;

class PlatformController extends AbstractController
{
    #[Route('/servicos/{slug}', name: 'app_catalog_platform', requirements: ['slug' => '[a-z0-9-]+'], methods: ['GET'])]
    public function show(string $slug, ServiceRepository $repository, PlatformCatalog $platforms): Response
    {
        if (!$platforms->has($slug)) {
            throw new NotFoundHttpException('Plataforma não encontrada.');
        }

        $all = $repository->findActiveForPublicCatalog();
        $services = $platforms->filter($all, $slug);

        if ($services === []) {
            throw new NotFoundHttpException('Nenhum serviço disponível para esta plataforma.');
        }

        $label = (string) $platforms->label($slug);
        $siteName = (string) $this->getParameter('seo.site_name');
        $minCents = min(array_map(static fn($s): int => $s->getPricePerThousandCents(), $services));

        return $this->render('catalog/platform.html.twig', [
            'title' => sprintf('Serviços para %s | %s', $label, $siteName),
            'description' => sprintf(
                'Serviços para %s no %s: compare preços por 1.000 unidades, quantidade mínima e máxima. A partir de R$ %s por 1.000.',
                $label,
                $siteName,
                number_format($minCents / 100, 2, ',', '.')
            ),
            'platform' => $label,
            'slug' => $slug,
            'services' => $services,
            'platforms' => $platforms->available($all),
        ]);
    }
}
