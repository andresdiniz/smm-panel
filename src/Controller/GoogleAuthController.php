<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\User;
use App\Entity\Wallet;
use App\Message\SendWelcomeEmailMessage;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

class GoogleAuthController extends AbstractController
{
    private const AUTH_URL     = 'https://accounts.google.com/o/oauth2/v2/auth';
    private const TOKEN_URL    = 'https://oauth2.googleapis.com/token';
    private const USERINFO_URL = 'https://openidconnect.googleapis.com/v1/userinfo';

    private ?string $clientId;
    private ?string $clientSecret;
    private ?string $redirectUriOverride;

    public function __construct(
        private readonly HttpClientInterface $http,
        private readonly EntityManagerInterface $em,
        private readonly Security $security,
        #[Autowire(env: 'default::GOOGLE_CLIENT_ID')] ?string $clientId,
        #[Autowire(env: 'default::GOOGLE_CLIENT_SECRET')] ?string $clientSecret,
        #[Autowire(env: 'default::GOOGLE_REDIRECT_URI')] ?string $redirectUriOverride,
    ) {
        $this->clientId            = self::clean($clientId);
        $this->clientSecret        = self::clean($clientSecret);
        $this->redirectUriOverride = self::clean($redirectUriOverride);
    }

    #[Route('/connect/google', name: 'app_google_start', methods: ['GET'])]
    public function start(Request $request): RedirectResponse
    {
        if ($this->getUser()) {
            return $this->redirectToRoute('app_dashboard');
        }
        if (!$this->clientId || !$this->clientSecret) {
            $this->addFlash('error', 'Login com Google não está configurado.');
            return $this->redirectToRoute('app_login');
        }

        $state = bin2hex(random_bytes(16));
        $request->getSession()->set('google_oauth_state', $state);

        return new RedirectResponse(self::AUTH_URL . '?' . http_build_query([
            'client_id'     => $this->clientId,
            'redirect_uri'  => $this->redirectUri(),
            'response_type' => 'code',
            'scope'         => 'openid email profile',
            'state'         => $state,
            'prompt'        => 'select_account',
        ]));
    }

    #[Route('/connect/google/check', name: 'app_google_check', methods: ['GET'])]
    public function check(
        Request $request,
        UserPasswordHasherInterface $hasher,
        MessageBusInterface $bus,
    ): RedirectResponse {
        $expected = $request->getSession()->remove('google_oauth_state');
        $state    = (string) $request->query->get('state', '');
        $code     = (string) $request->query->get('code', '');

        if (!$expected || !hash_equals((string) $expected, $state) || $code === '' || $request->query->has('error')) {
            return $this->fail('Não foi possível entrar com o Google. Tente novamente.');
        }

        try {
            $token = $this->http->request('POST', self::TOKEN_URL, ['body' => [
                'code'          => $code,
                'client_id'     => $this->clientId,
                'client_secret' => $this->clientSecret,
                'redirect_uri'  => $this->redirectUri(),
                'grant_type'    => 'authorization_code',
            ]])->toArray();

            $info = $this->http->request('GET', self::USERINFO_URL, [
                'auth_bearer' => $token['access_token'] ?? '',
            ])->toArray();
        } catch (\Throwable) {
            return $this->fail('Falha ao comunicar com o Google. Tente novamente.');
        }

        $sub   = (string) ($info['sub'] ?? '');
        $email = strtolower(trim((string) ($info['email'] ?? '')));
        if ($sub === '' || $email === '' || ($info['email_verified'] ?? false) !== true) {
            return $this->fail('Sua conta Google precisa ter um e-mail verificado.');
        }

        $repo = $this->em->getRepository(User::class);
        $user = $repo->findOneBy(['googleId' => $sub]) ?? $repo->findOneBy(['email' => $email]);
        $isNew = false;

        if ($user === null) {
            $isNew = true;
            $name = trim((string) ($info['name'] ?? '')) ?: strstr($email, '@', true);
            $user = (new User())
                ->setEmail($email)
                ->setName(mb_substr($name, 0, 120))
                ->setRoles(['ROLE_USER'])
                ->setActive(true);
            $user->setPassword($hasher->hashPassword($user, bin2hex(random_bytes(32))));
            $this->em->persist($user);

            $wallet = new Wallet();
            $wallet->setUser($user);
            $wallet->setBalanceCents(0);
            $this->em->persist($wallet);
        }

        if (!$user->isActive()) {
            return $this->fail('Conta desativada. Entre em contato com o suporte.');
        }

        if ($user->getGoogleId() === null) {
            $user->setGoogleId($sub);
        }

        $this->em->flush();

        if ($isNew) {
            $bus->dispatch(new SendWelcomeEmailMessage($user->getId()));
        }

        $this->security->login($user, 'security.authenticator.form_login.main', 'main');

        return $this->redirectToRoute('app_dashboard');
    }

    private function redirectUri(): string
    {
        $uri = $this->redirectUriOverride
            ?: $this->generateUrl('app_google_check', [], UrlGeneratorInterface::ABSOLUTE_URL);

        $host = (string) parse_url($uri, PHP_URL_HOST);
        if (!in_array($host, ['localhost', '127.0.0.1'], true)) {
            $uri = (string) preg_replace('#^http://#i', 'https://', $uri);
        }

        return $uri;
    }

    private static function clean(?string $value): ?string
    {
        $value = trim((string) $value);

        if (preg_match('/^\[[^\]]*\]\(([^)]*)\)$/', $value, $m)) {
            $value = $m[1];
        } elseif (preg_match('/^\[([^\]]*)\]$/', $value, $m)) {
            $value = $m[1];
        }

        $value = trim($value, " \t\n\r\0\x0B\"'");

        return $value === '' ? null : $value;
    }

    private function fail(string $message): RedirectResponse
    {
        $this->addFlash('error', $message);
        return $this->redirectToRoute('app_login');
    }
}
