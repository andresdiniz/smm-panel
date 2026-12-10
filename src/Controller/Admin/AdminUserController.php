<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Entity\Order;
use App\Entity\Payment;
use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Knp\Component\Pager\PaginatorInterface;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[Route('/admin/usuarios', name: 'admin_user_')]
#[IsGranted('ROLE_ADMIN')]
class AdminUserController extends AbstractController
{
    /** Papéis que o admin pode atribuir (ROLE_USER é sempre implícito). */
    private const ASSIGNABLE_ROLES = ['ROLE_ADMIN', 'ROLE_SUPPORT', 'ROLE_RESELLER'];

    public function __construct(
        private readonly EntityManagerInterface       $em,
        private readonly PaginatorInterface           $paginator,
        private readonly UserPasswordHasherInterface  $hasher,
        private readonly LoggerInterface              $logger,
    ) {}

    #[Route('', name: 'index', methods: ['GET'])]
    public function index(Request $request): Response
    {
        $search = $request->query->get('q');
        if (!is_string($search)) {
            $search = null;
        }

        $qb = $this->em->getRepository(User::class)
            ->createQueryBuilder('u')
            ->orderBy('u.createdAt', 'DESC');

        if ($search) {
            $qb->andWhere('u.email LIKE :q OR u.name LIKE :q')
               ->setParameter('q', '%'.$search.'%');
        }

        $pagination = $this->paginator->paginate($qb, $request->query->getInt('page', 1), 30);

        return $this->render('admin/user/index.html.twig', [
            'pagination' => $pagination,
            'search'     => $search,
        ]);
    }

    #[Route('/novo', name: 'new', methods: ['GET', 'POST'])]
    public function new(Request $request): Response
    {
        if ($request->isMethod('POST')) {
            $token = $request->request->get('_token');
            if (!is_string($token) || !$this->isCsrfTokenValid('new_user', $token)) {
                $this->addFlash('error', 'Sessão expirada. Recarregue a página e tente novamente.');
                return $this->render('admin/user/new.html.twig');
            }

            $name          = trim((string) $request->request->get('name', ''));
            $email         = strtolower(trim((string) $request->request->get('email', '')));
            $plainPassword = (string) $request->request->get('password', '');

            $error = null;
            if ($name === '') {
                $error = 'Informe o nome do usuário.';
            } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $error = 'Informe um e-mail válido.';
            } elseif (mb_strlen($plainPassword) < 8) {
                $error = 'A senha é obrigatória e deve ter pelo menos 8 caracteres.';
            } elseif ($this->em->getRepository(User::class)->findOneBy(['email' => $email]) !== null) {
                $error = 'Já existe um usuário com este e-mail.';
            }

            if ($error !== null) {
                $this->addFlash('error', $error);
                return $this->render('admin/user/new.html.twig');
            }

            $user = new User();
            $user->setName($name);
            $user->setEmail($email);
            $user->setRoles($this->submittedRoles($request));
            $user->setPassword($this->hasher->hashPassword($user, $plainPassword));

            $this->em->persist($user);
            $this->em->flush();

            $this->logger->info('Usuário criado pelo administrador.', [
                'user_id' => $user->getId(),
                'admin' => $this->getUser()?->getUserIdentifier(),
                'roles' => $user->getRoles(),
            ]);

            $this->addFlash('success', 'Usuário criado com sucesso.');
            return $this->redirectToRoute('admin_user_show', ['id' => $user->getId()]);
        }

        return $this->render('admin/user/new.html.twig');
    }

    #[Route('/{id}', name: 'show', methods: ['GET'])]
    public function show(User $user): Response
    {
        return $this->render('admin/user/show.html.twig', ['user' => $user]);
    }

    #[Route('/{id}/edit', name: 'edit', methods: ['GET', 'POST'])]
    public function edit(User $user, Request $request): Response
    {
        if ($request->isMethod('POST')) {
            $token = $request->request->get('_token');
            if (!is_string($token) || !$this->isCsrfTokenValid('edit_user_'.$user->getId(), $token)) {
                $this->addFlash('error', 'Sessão expirada. Recarregue a página e tente novamente.');
                return $this->redirectToRoute('admin_user_edit', ['id' => $user->getId()]);
            }

            $name = trim((string) $request->request->get('name', ''));
            if ($name === '' || mb_strlen($name) > 255) {
                $this->addFlash('error', 'Informe um nome com até 255 caracteres.');
                return $this->redirectToRoute('admin_user_edit', ['id' => $user->getId()]);
            }

            $roles = $this->submittedRoles($request);
            $isSelf = $user->getId() === $this->getUser()?->getId();
            if ($isSelf && in_array('ROLE_ADMIN', $user->getRoles(), true) && !in_array('ROLE_ADMIN', $roles, true)) {
                $this->addFlash('error', 'Você não pode remover o seu próprio acesso de administrador.');
                return $this->redirectToRoute('admin_user_edit', ['id' => $user->getId()]);
            }

            $previousRoles = $user->getRoles();
            $user->setName($name);
            $user->setRoles($roles);
            $this->em->flush();

            $this->logger->info('Usuário alterado pelo administrador.', [
                'user_id' => $user->getId(),
                'admin' => $this->getUser()?->getUserIdentifier(),
                'roles_from' => $previousRoles,
                'roles_to' => $user->getRoles(),
            ]);

            $this->addFlash('success', 'Usuário atualizado.');
            return $this->redirectToRoute('admin_user_show', ['id' => $user->getId()]);
        }
        return $this->render('admin/user/edit.html.twig', ['user' => $user]);
    }

    #[Route('/{id}/toggle', name: 'toggle', methods: ['POST'])]
    public function toggle(User $user, Request $request): Response
    {
        if ($user->getId() === $this->getUser()?->getId()) {
            $this->addFlash('error', 'Você não pode desativar a própria conta.');
            return $this->redirectToRoute('admin_user_show', ['id' => $user->getId()]);
        }

        if ($this->isCsrfTokenValid('toggle_user_'.$user->getId(), $request->request->get('_token'))) {
            $user->setActive(!$user->isActive());
            $this->em->flush();

            $this->logger->info('Status do usuário alterado pelo administrador.', [
                'user_id' => $user->getId(),
                'admin' => $this->getUser()?->getUserIdentifier(),
                'active' => $user->isActive(),
            ]);

            $this->addFlash('success', 'Status do usuário alterado.');
        }
        return $this->redirectToRoute('admin_user_show', ['id' => $user->getId()]);
    }

    #[Route('/{id}/delete', name: 'delete', methods: ['POST'])]
    public function delete(User $user, Request $request): Response
    {
        if ($user->getId() === $this->getUser()?->getId()) {
            $this->addFlash('error', 'Você não pode excluir a própria conta.');
            return $this->redirectToRoute('admin_user_show', ['id' => $user->getId()]);
        }

        if ($this->isCsrfTokenValid('delete_user_'.$user->getId(), $request->request->get('_token'))) {
            $hasOrders = $this->em->getRepository(Order::class)->count(['user' => $user]) > 0;
            $hasPayments = $this->em->getRepository(Payment::class)->count(['user' => $user]) > 0;
            if ($hasOrders || $hasPayments) {
                $this->addFlash('error', 'Este usuário tem pedidos ou pagamentos e não pode ser excluído sem apagar o histórico financeiro. Desative a conta.');
                return $this->redirectToRoute('admin_user_show', ['id' => $user->getId()]);
            }

            $this->logger->warning('Usuário excluído pelo administrador.', [
                'user_id' => $user->getId(),
                'admin' => $this->getUser()?->getUserIdentifier(),
            ]);

            $this->em->remove($user);
            $this->em->flush();
            $this->addFlash('success', 'Usuário removido.');
        }
        return $this->redirectToRoute('admin_user_index');
    }

    /**
     * @return list<string>
     */
    private function submittedRoles(Request $request): array
    {
        $submitted = array_filter(
            $request->request->all('roles'),
            static fn (mixed $role): bool => is_string($role),
        );
        $roles = array_values(array_intersect(self::ASSIGNABLE_ROLES, $submitted));

        return $roles !== [] ? $roles : ['ROLE_USER'];
    }
}
