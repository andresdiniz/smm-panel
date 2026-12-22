<?php

declare(strict_types=1);

namespace App\Controller;

use App\Billing\DynamicGatewayLoader;
use App\Billing\Exception\GatewayException;
use App\Entity\GuestCheckout;
use App\Entity\Payment;
use App\Entity\ProviderCredential;
use App\Entity\User;
use App\Entity\Wallet;
use App\Repository\PaymentRepository;
use App\Repository\ProviderCredentialRepository;
use App\Repository\ServiceRepository;
use App\Repository\UserRepository;
use App\Service\PasswordResetService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\Routing\Attribute\Route;

/** Checkout publico: sem senha, mas com uma conta segura criada para o comprador. */
#[Route('/pedido', name: 'app_guest_checkout_')]
final class GuestCheckoutController extends AbstractController
{
    private const PIX_FEE_RATE = 0.0099;

    public function __construct(
        private readonly ServiceRepository $services,
        private readonly UserRepository $users,
        private readonly ProviderCredentialRepository $credentials,
        private readonly DynamicGatewayLoader $gateways,
        private readonly EntityManagerInterface $em,
        private readonly UserPasswordHasherInterface $passwordHasher,
        private readonly PasswordResetService $passwordReset,
        private readonly PaymentRepository $payments,
        #[Autowire(service: 'limiter.guest_checkout')]
        private readonly RateLimiterFactory $guestCheckoutLimiter,
    ) {}

    #[Route('', name: 'new', methods: ['GET'])]
    public function new(): Response
    {
        if ($this->getUser()) {
            return $this->redirectToRoute('app_order_new');
        }

        return $this->render('guest_checkout/new.html.twig', [
            'servicesGrouped' => $this->services->findAllGroupedByCategory(),
        ]);
    }

    #[Route('', name: 'create', methods: ['POST'])]
    public function create(Request $request): Response
    {
        if ($this->getUser()) {
            return $this->redirectToRoute('app_order_new');
        }
        if (!$this->isCsrfTokenValid('guest_checkout_create', (string) $request->request->get('_token'))) {
            $this->addFlash('error', 'Sua sessao expirou. Atualize a pagina e tente novamente.');
            return $this->redirectToRoute('app_guest_checkout_new');
        }
        if (!$this->guestCheckoutLimiter->create($request->getClientIp() ?? 'unknown')->consume()->isAccepted()) {
            $this->addFlash('error', 'Muitas tentativas de checkout. Aguarde alguns minutos antes de tentar novamente.');
            return $this->redirectToRoute('app_guest_checkout_new');
        }

        $serviceId = $request->request->getInt('service_id');
        $quantity = $request->request->getInt('quantity');
        $targetUrl = trim($request->request->getString('target_url'));
        $name = trim($request->request->getString('name'));
        $email = mb_strtolower(trim($request->request->getString('email')), 'UTF-8');
        $cpf = preg_replace('/\D/', '', $request->request->getString('cpf'));
        $phoneDigits = preg_replace('/\D/', '', $request->request->getString('phone'));

        $service = $this->services->find($serviceId);
        if (!$service || !$service->isActive()
            || !filter_var($targetUrl, FILTER_VALIDATE_URL)
            || $quantity < $service->getMinQty() || $quantity > $service->getMaxQty()
            || $name === '' || mb_strlen($name) > 120
            || !filter_var($email, FILTER_VALIDATE_EMAIL) || mb_strlen($email) > 180
            || strlen($cpf) !== 11 || !in_array(strlen($phoneDigits), [10, 11], true)
        ) {
            $this->addFlash('error', 'Confira os dados do pedido, seu nome, e-mail, CPF e telefone.');
            return $this->redirectToRoute('app_guest_checkout_new');
        }

        if ($this->users->findOneByNormalizedEmail($email) !== null) {
            $this->addFlash('error', 'Este e-mail ja possui uma conta. Entre para concluir seu pedido com seguranca.');
            return $this->redirectToRoute('app_login');
        }

        $gatewaySlug = $this->resolveDefaultGateway();
        if ($gatewaySlug === null) {
            $this->addFlash('error', 'O Pix esta indisponivel no momento. Tente novamente em alguns minutos.');
            return $this->redirectToRoute('app_guest_checkout_new');
        }

        $amountCents = $service->calculatePriceCents($quantity);
        $chargedCents = $this->grossUpPix($amountCents);
        $user = (new User())
            ->setName($name)
            ->setEmail($email)
            ->setPhone($phoneDigits)
            ->setRoles(['ROLE_USER'])
            ->setActive(true);
        // A senha aleatoria nunca e enviada: o acesso e definido pelo link seguro no e-mail.
        $user->setPassword($this->passwordHasher->hashPassword($user, bin2hex(random_bytes(32))));
        $wallet = (new Wallet())->setUser($user)->setBalanceCents(0);

        $checkout = (new GuestCheckout())
            ->setUser($user)
            ->setService($service)
            ->setTargetUrl($targetUrl)
            ->setQuantity($quantity)
            ->setAmountCents($amountCents);

        $this->em->persist($user);
        $this->em->persist($wallet);
        $this->em->persist($checkout);
        $this->em->flush();

        try {
            $payment = $this->gateways->load($gatewaySlug)->createDeposit(
                $user, $chargedCents, Payment::METHOD_PIX, $cpf, '+55'.$phoneDigits,
            );
            $payment->setGuestCheckout($checkout);
            $this->em->flush();
        } catch (GatewayException|\InvalidArgumentException|\RuntimeException) {
            $this->addFlash('error', 'Nao foi possivel gerar o Pix agora. Tente novamente em alguns minutos.');
            return $this->redirectToRoute('app_guest_checkout_new');
        }

        $this->passwordReset->issueFor($user);
        $request->getSession()->set('guest_checkout_payment_id', $payment->getId());

        return $this->redirectToRoute('app_guest_checkout_pix', ['id' => $payment->getId()]);
    }

    #[Route('/pix/{id}', name: 'pix', requirements: ['id' => '\\d+'], methods: ['GET'])]
    public function pix(int $id, Request $request): Response
    {
        $payment = $this->privatePayment($id, $request);
        if ($payment === null) {
            throw $this->createNotFoundException('Checkout nao encontrado.');
        }

        return $this->render('guest_checkout/pix.html.twig', ['payment' => $payment]);
    }

    #[Route('/pix/{id}/status', name: 'status', requirements: ['id' => '\\d+'], methods: ['GET'])]
    public function status(int $id, Request $request): JsonResponse
    {
        $payment = $this->privatePayment($id, $request);
        if ($payment === null) {
            throw $this->createNotFoundException('Checkout nao encontrado.');
        }
        $order = $payment->getGuestCheckout()?->getOrder();
        $response = $this->json([
            'status' => $payment->getStatus(),
            'orderId' => $order?->getId(),
        ]);
        $response->headers->set('Cache-Control', 'no-store, private');
        return $response;
    }

    private function privatePayment(int $id, Request $request): ?Payment
    {
        if ($request->getSession()->get('guest_checkout_payment_id') !== $id) {
            return null;
        }
        $payment = $this->payments->find($id);
        return $payment?->getGuestCheckout() !== null ? $payment : null;
    }

    private function resolveDefaultGateway(): ?string
    {
        $active = $this->credentials->findAllActiveByType(ProviderCredential::TYPE_PAYMENT);
        foreach (['asaas', 'mercadopago', 'pagbank'] as $preferred) {
            if (isset($active[$preferred])) {
                return $preferred;
            }
        }
        return array_key_first($active);
    }

    /** Valor cobrado para que o saldo liquido cubra exatamente o servico e a taxa Pix. */
    private function grossUpPix(int $amountCents): int
    {
        $gross = $amountCents;
        while ($gross - (int) ceil($gross * self::PIX_FEE_RATE) < $amountCents) {
            ++$gross;
        }
        return $gross;
    }
}
