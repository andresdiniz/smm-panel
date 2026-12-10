<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Entity\Order;
use App\Entity\Service;
use App\Service\ServicePriceSyncService;
use Doctrine\ORM\EntityManagerInterface;
use Knp\Component\Pager\PaginatorInterface;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[Route('/admin/servicos', name: 'admin_service_')]
#[IsGranted('ROLE_ADMIN')]
class AdminServiceController extends AbstractController
{
    public function __construct(
        private readonly EntityManagerInterface  $em,
        private readonly PaginatorInterface      $paginator,
        private readonly ServicePriceSyncService $priceSync,
        private readonly LoggerInterface         $logger,
    ) {}

    #[Route('', name: 'index', methods: ['GET'])]
    public function index(Request $request): Response
    {
        $search   = $request->query->get('q');
        $category = $request->query->get('category');
        if (!is_string($search)) {
            $search = null;
        }
        if (!is_string($category)) {
            $category = null;
        }

        $qb = $this->em->getRepository(Service::class)
            ->createQueryBuilder('s')
            ->orderBy('s.category', 'ASC')
            ->addOrderBy('s.id', 'ASC');

        if ($search) {
            $qb->andWhere('s.name LIKE :q OR s.externalServiceId LIKE :q OR s.category LIKE :q')
               ->setParameter('q', '%'.$search.'%');
        }

        if ($category) {
            $qb->andWhere('s.category = :cat')
               ->setParameter('cat', $category);
        }

        $categoryRows = $this->em->getRepository(Service::class)
            ->createQueryBuilder('s')
            ->select('s.category AS category, COUNT(s.id) AS total')
            ->where('s.category IS NOT NULL')
            ->andWhere("s.category <> ''")
            ->groupBy('s.category')
            ->orderBy('s.category', 'ASC')
            ->getQuery()
            ->getArrayResult();

        $categories = array_map(
            static fn(array $row): array => [
                'category' => (string) $row['category'],
                'total' => (int) $row['total'],
            ],
            $categoryRows
        );

        $pagination = $this->paginator->paginate($qb, $request->query->getInt('page', 1), 50);

        return $this->render('admin/service/index.html.twig', [
            'pagination' => $pagination,
            'search'     => $search,
            'category'   => $category,
            'categories' => $categories,
        ]);
    }

    #[Route('/{id}/edit', name: 'edit', methods: ['GET', 'POST'])]
    public function edit(Service $service, Request $request): Response
    {
        $providerConfig = $this->priceSync->getProviderConfig($service);

        if ($request->isMethod('POST')) {
            $token = $request->request->get('_token');
            if (!is_string($token) || !$this->isCsrfTokenValid('edit_service_'.$service->getId(), $token)) {
                return $this->editError($service, 'Sessão expirada. Recarregue a página e tente novamente.');
            }

            $name = trim((string) $request->request->get('name', ''));
            if ($name === '') {
                return $this->editError($service, 'Informe o nome do serviço.');
            }

            $minQty = (int) $request->request->get('minQty', $service->getMinQty());
            $maxQty = (int) $request->request->get('maxQty', $service->getMaxQty());
            if ($minQty < 1 || $maxQty < $minQty) {
                return $this->editError($service, 'A quantidade mínima deve ser pelo menos 1 e a máxima não pode ser menor que a mínima.');
            }

            $priceCents = $request->request->get('pricePerThousandCents');
            $hasPrice = is_string($priceCents) && $priceCents !== '';
            if ($hasPrice && (!ctype_digit($priceCents))) {
                return $this->editError($service, 'O preço por 1.000 deve ser um número inteiro de centavos, maior ou igual a zero.');
            }

            $profitPercent = $request->request->get('profitPercent');
            $hasProfit = is_string($profitPercent) && $profitPercent !== '';
            if ($hasProfit && (!is_numeric($profitPercent) || (float) $profitPercent <= -99 || (float) $profitPercent > 1000)) {
                return $this->editError($service, 'O lucro individual deve estar entre -99% (exclusivo) e 1000%.');
            }

            $previous = [
                'price_cents' => $service->getPricePerThousandCents(),
                'active' => $service->isActive(),
            ];

            $service->setName($name);
            $service->setCategory((string) $request->request->get('category', $service->getCategory()));
            $service->setDescription((string) $request->request->get('description', $service->getDescription()));
            // Checkbox desmarcado não envia o campo: a presença da chave é o valor.
            $service->setActive($request->request->has('active'));
            $service->setMinQty($minQty);
            $service->setMaxQty($maxQty);

            if ($hasPrice) {
                $service->setPricePerThousandCents((int) $priceCents);
            }
            if ($hasProfit) {
                $service->setProfitPercent((float) $profitPercent);
            }
            if ($hasPrice) {
                $this->priceSync->recalcProfitFromPrice($service);
            }

            $this->em->flush();

            $this->logger->info('Serviço alterado pelo administrador.', [
                'service_id' => $service->getId(),
                'admin' => $this->getUser()?->getUserIdentifier(),
                'price_from' => $previous['price_cents'],
                'price_to' => $service->getPricePerThousandCents(),
                'active_from' => $previous['active'],
                'active_to' => $service->isActive(),
            ]);

            $this->addFlash('success', 'Serviço atualizado.');
            return $this->redirectToRoute('admin_service_index');
        }

        return $this->render('admin/service/edit.html.twig', [
            'service' => $service,
            'providerConfig' => $providerConfig,
        ]);
    }

    #[Route('/{id}/delete', name: 'delete', methods: ['POST'])]
    public function delete(Service $service, Request $request): Response
    {
        if ($this->isCsrfTokenValid('delete_service_'.$service->getId(), $request->request->get('_token'))) {
            if ($this->em->getRepository(Order::class)->count(['service' => $service]) > 0) {
                $this->addFlash('error', 'Este serviço tem pedidos e não pode ser excluído sem apagar o histórico. Desative o serviço.');
                return $this->redirectToRoute('admin_service_index');
            }

            $this->logger->warning('Serviço excluído pelo administrador.', [
                'service_id' => $service->getId(),
                'admin' => $this->getUser()?->getUserIdentifier(),
            ]);

            $this->em->remove($service);
            $this->em->flush();
            $this->addFlash('success', 'Serviço removido.');
        }
        return $this->redirectToRoute('admin_service_index');
    }

    private function editError(Service $service, string $message): RedirectResponse
    {
        $this->addFlash('error', $message);

        return $this->redirectToRoute('admin_service_edit', ['id' => $service->getId()]);
    }
}
