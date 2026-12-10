<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Entity\AdminAuditLog;
use Doctrine\ORM\EntityManagerInterface;
use Knp\Component\Pager\PaginatorInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[Route('/admin/auditoria', name: 'admin_audit_')]
#[IsGranted('ROLE_ADMIN')]
final class AdminAuditLogController extends AbstractController
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly PaginatorInterface $paginator,
    ) {
    }

    #[Route('', name: 'index', methods: ['GET'])]
    public function index(Request $request): Response
    {
        $search = $request->query->get('q');
        if (!is_string($search)) {
            $search = null;
        }

        $qb = $this->em->getRepository(AdminAuditLog::class)
            ->createQueryBuilder('a')
            ->orderBy('a.createdAt', 'DESC')
            ->addOrderBy('a.id', 'DESC');

        if ($search !== null && $search !== '') {
            $qb->andWhere('a.adminEmail LIKE :q OR a.route LIKE :q OR a.path LIKE :q OR a.payload LIKE :q')
               ->setParameter('q', '%'.$search.'%');
        }

        $pagination = $this->paginator->paginate($qb, $request->query->getInt('page', 1), 50);

        return $this->render('admin/audit/index.html.twig', [
            'pagination' => $pagination,
            'search' => $search,
        ]);
    }
}
