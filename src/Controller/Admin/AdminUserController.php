<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Knp\Component\Pager\PaginatorInterface;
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
    public function __construct(
        private readonly EntityManagerInterface       $em,
        private readonly PaginatorInterface           $paginator,
        private readonly UserPasswordHasherInterface  $hasher,
    ) {}

    #[Route('', name: 'index', methods: ['GET'])]
    public function index(Request $request): Response
    {
        $search = $request->query->get('q');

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
            $user->setRoles($request->request->all('roles') ?: ['ROLE_USER']);
            $user->setPassword($this->hasher->hashPassword($user, $plainPassword));

            $this->em->persist($user);
            $this->em->flush();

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
            $user->setName($request->request->get('name', $user->getName()));
            $roles = $request->request->all('roles') ?: ['ROLE_USER'];
            $user->setRoles($roles);
            $this->em->flush();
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
            $this->em->remove($user);
            $this->em->flush();
            $this->addFlash('success', 'Usuário removido.');
        }
        return $this->redirectToRoute('admin_user_index');
    }
}
