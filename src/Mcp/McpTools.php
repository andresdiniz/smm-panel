<?php

declare(strict_types=1);

namespace App\Mcp;

use App\Billing\DynamicGatewayLoader;
use App\Billing\Exception\GatewayException;
use App\Entity\ApiToken;
use App\Entity\Order;
use App\Entity\OrderLog;
use App\Entity\Payment;
use App\Entity\ProviderCredential;
use App\Entity\Service;
use App\Entity\User;
use App\Entity\Wallet;
use App\Enum\TransactionType;
use App\Message\Order\SyncOrderStatusMessage;
use App\Message\SendWelcomeEmailMessage;
use App\Repository\ApiTokenRepository;
use App\Repository\PaymentRepository;
use App\Repository\ProviderCredentialRepository;
use App\Repository\WalletRepository;
use App\Smm\Exception\ProviderBusinessException;
use App\Smm\SmmProviderRegistry;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DelayStamp;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * Ferramentas do servidor MCP: cadastro, login, saldo (Pix) e pedidos.
 * Usa as mesmas regras do site (carteira, gateway, provedores SMM).
 */
final class McpTools
{
    private const NAMES = [
        'list_services', 'register_account', 'login', 'get_balance', 'add_balance',
        'check_deposit', 'quote_order', 'create_order', 'get_order',
    ];
    private const MIN_DEPOSIT_CENTS = 1000;
    private const MAX_DEPOSIT_CENTS = 100000;

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly ApiTokenRepository $tokens,
        private readonly WalletRepository $wallets,
        private readonly PaymentRepository $payments,
        private readonly ProviderCredentialRepository $credentials,
        private readonly DynamicGatewayLoader $gatewayLoader,
        private readonly SmmProviderRegistry $registry,
        private readonly UserPasswordHasherInterface $hasher,
        private readonly MessageBusInterface $bus,
        private readonly McpRateLimiter $limiter,
        private readonly LoggerInterface $logger,
        #[Autowire('%seo.site_url%')]
        private readonly string $siteUrl,
    ) {
    }

    public function has(string $name): bool
    {
        return in_array($name, self::NAMES, true);
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function definitions(): array
    {
        $serviceId = ['type' => 'integer', 'description' => 'ID do servico, obtido em list_services.'];
        $quantity = ['type' => 'integer', 'description' => 'Quantidade desejada, entre o minimo e o maximo do servico.'];
        $link = ['type' => 'string', 'description' => 'Link publico (http ou https) do perfil ou da publicacao que recebera o servico.'];

        return [
            $this->def('list_services', 'Listar servicos', 'Lista os servicos ativos com preco por 1.000 unidades e limites de quantidade. Nao exige conta.', [
                'search' => ['type' => 'string', 'description' => 'Texto para buscar no nome, categoria ou descricao (ex.: instagram seguidores).'],
                'category' => ['type' => 'string', 'description' => 'Filtra por parte do nome da categoria.'],
                'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 100, 'description' => 'Itens por pagina. Padrao 25.'],
                'offset' => ['type' => 'integer', 'minimum' => 0, 'description' => 'Quantos itens pular.'],
            ], [], false, true),
            $this->def('register_account', 'Criar conta', 'Cria uma conta com carteira zerada e devolve um api_token. O proprio usuario precisa aceitar os termos de uso (https://acheireviews.com.br/termos): so envie accept_terms=true se ele aceitou.', [
                'name' => ['type' => 'string', 'minLength' => 2, 'maxLength' => 120, 'description' => 'Nome completo.'],
                'email' => ['type' => 'string', 'format' => 'email', 'description' => 'E-mail da conta.'],
                'password' => ['type' => 'string', 'minLength' => 8, 'maxLength' => 72, 'description' => 'Senha, de 8 a 72 caracteres.'],
                'accept_terms' => ['type' => 'boolean', 'description' => 'true somente se o usuario aceitou os termos de uso.'],
                'marketing_consent' => ['type' => 'boolean', 'description' => 'true somente se o usuario aceitou receber novidades por e-mail. Padrao false.'],
            ], ['name', 'email', 'password', 'accept_terms'], false, false),
            $this->def('login', 'Entrar', 'Valida e-mail e senha e devolve um novo api_token para as demais ferramentas.', [
                'email' => ['type' => 'string', 'format' => 'email'],
                'password' => ['type' => 'string'],
            ], ['email', 'password'], false, false),
            $this->def('get_balance', 'Ver saldo', 'Mostra o saldo da carteira em reais.', [], [], true, true),
            $this->def('add_balance', 'Adicionar saldo (Pix)', 'Gera uma cobranca Pix para recarregar a carteira e devolve o codigo copia e cola. O saldo e creditado apos a confirmacao do pagamento, ja descontada a taxa do gateway. Valor de R$ 10,00 a R$ 1.000,00. Cartao so pelo site.', [
                'amount_brl' => ['type' => 'number', 'minimum' => 10, 'maximum' => 1000, 'description' => 'Valor em reais, por exemplo 25.50.'],
                'cpf' => ['type' => 'string', 'description' => 'CPF do pagador, 11 digitos. Usado so para emitir a cobranca e nao e salvo.'],
                'phone' => ['type' => 'string', 'description' => 'Telefone com DDD, 10 ou 11 digitos.'],
            ], ['amount_brl', 'cpf', 'phone'], true, false),
            $this->def('check_deposit', 'Consultar recarga', 'Consulta o status de uma recarga criada por add_balance e o saldo atual.', [
                'payment_id' => ['type' => 'integer', 'description' => 'payment_id devolvido por add_balance.'],
            ], ['payment_id'], true, true),
            $this->def('quote_order', 'Cotar pedido', 'Calcula o valor de um pedido sem cria-lo. Com api_token, informa tambem se o saldo e suficiente.', [
                'service_id' => $serviceId,
                'quantity' => $quantity,
                'link' => $link,
            ], ['service_id', 'quantity'], true, true),
            $this->def('create_order', 'Criar pedido', 'Cria um pedido e debita o valor do saldo. Antes, mostre ao usuario servico, quantidade, link e total, e so envie confirm=true depois da confirmacao dele. Se o provedor recusar, o valor volta ao saldo.', [
                'service_id' => $serviceId,
                'quantity' => $quantity,
                'link' => $link,
                'confirm' => ['type' => 'boolean', 'description' => 'true somente apos o usuario confirmar o resumo do pedido.'],
            ], ['service_id', 'quantity', 'link', 'confirm'], true, false, true),
            $this->def('get_order', 'Consultar pedido', 'Mostra o status de um pedido da conta.', [
                'order_id' => ['type' => 'integer', 'description' => 'order_id devolvido por create_order.'],
            ], ['order_id'], true, true),
        ];
    }

    /**
     * @param array<string, mixed> $args
     * @return array{isError: bool, data: array<string, mixed>}
     */
    public function call(string $name, array $args, ?string $bearer, string $ip): array
    {
        try {
            $data = match ($name) {
                'list_services' => $this->listServices($args),
                'register_account' => $this->registerAccount($args, $ip),
                'login' => $this->login($args, $ip),
                'get_balance' => $this->getBalance($args, $bearer),
                'add_balance' => $this->addBalance($args, $bearer),
                'check_deposit' => $this->checkDeposit($args, $bearer),
                'quote_order' => $this->quoteOrder($args, $bearer),
                'create_order' => $this->createOrder($args, $bearer),
                'get_order' => $this->getOrder($args, $bearer),
            };

            return ['isError' => false, 'data' => $data];
        } catch (McpToolException $e) {
            return ['isError' => true, 'data' => ['error' => $e->getErrorCode(), 'message' => $e->getMessage()] + $e->getExtra()];
        } catch (\Throwable $e) {
            $this->logger->error('MCP: falha na ferramenta.', [
                'tool' => $name,
                'exception' => $e::class,
                'at' => $e->getFile() . ':' . $e->getLine(),
            ]);

            return ['isError' => true, 'data' => [
                'error' => 'internal_error',
                'message' => 'Erro interno ao executar a ferramenta. Tente novamente em instantes.',
            ]];
        }
    }

    /**
     * @param array<string, mixed> $props
     * @param list<string> $required
     * @return array<string, mixed>
     */
    private function def(string $name, string $title, string $description, array $props, array $required, bool $auth, bool $readOnly, bool $destructive = false): array
    {
        if ($auth) {
            $props['api_token'] = [
                'type' => 'string',
                'description' => 'Token da API (de login ou register_account). Dispensavel se o cliente MCP enviar o cabecalho Authorization: Bearer <token>.',
            ];
        }

        $schema = ['type' => 'object', 'properties' => $props, 'additionalProperties' => false];
        if ($required !== []) {
            $schema['required'] = $required;
        }

        return [
            'name' => $name,
            'title' => $title,
            'description' => $description,
            'inputSchema' => $schema,
            'annotations' => [
                'title' => $title,
                'readOnlyHint' => $readOnly,
                'destructiveHint' => $destructive,
                'idempotentHint' => $readOnly,
                'openWorldHint' => true,
            ],
        ];
    }

    /**
     * @param array<string, mixed> $args
     * @return array<string, mixed>
     */
    private function listServices(array $args): array
    {
        $search = mb_strtolower($this->text($args['search'] ?? null, 100));
        $category = mb_strtolower($this->text($args['category'] ?? null, 100));
        $limit = min(100, max(1, (int) ($args['limit'] ?? 25)));
        $offset = max(0, (int) ($args['offset'] ?? 0));

        $all = $this->em->getRepository(Service::class)->findBy(['active' => true], ['name' => 'ASC']);
        $matched = array_values(array_filter($all, static function (Service $service) use ($search, $category): bool {
            if ($category !== '' && !str_contains(mb_strtolower((string) $service->getCategory()), $category)) {
                return false;
            }
            if ($search === '') {
                return true;
            }

            return str_contains(mb_strtolower($service->getName() . ' ' . $service->getCategory() . ' ' . $service->getDescription()), $search);
        }));

        $items = array_map(fn (Service $service): array => [
            'service_id' => $service->getId(),
            'name' => $service->getName(),
            'category' => $service->getCategory(),
            'description' => mb_substr((string) $service->getDescription(), 0, 200),
            'min_quantity' => $service->getMinQty(),
            'max_quantity' => $service->getMaxQty(),
            'price_per_1000_brl' => $service->getPricePerThousandCents() / 100,
            'url' => rtrim($this->siteUrl, '/') . '/servico/' . $service->getId(),
        ], array_slice($matched, $offset, $limit));

        return [
            'total' => count($matched),
            'returned' => count($items),
            'offset' => $offset,
            'currency' => 'BRL',
            'services' => $items,
        ];
    }

    /**
     * @param array<string, mixed> $args
     * @return array<string, mixed>
     */
    private function registerAccount(array $args, string $ip): array
    {
        if (!$this->limiter->allow('register_ip', $ip, 20, 3600)) {
            throw new McpToolException('rate_limited', 'Muitas tentativas de cadastro. Tente novamente mais tarde.');
        }

        $name = $this->text($args['name'] ?? null, 120);
        $email = mb_strtolower($this->text($args['email'] ?? null, 180));
        $password = is_string($args['password'] ?? null) ? $args['password'] : '';

        if (mb_strlen($name) < 2) {
            throw new McpToolException('invalid_name', 'Informe o nome completo (minimo 2 caracteres).');
        }
        if ($email === '' || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            throw new McpToolException('invalid_email', 'E-mail invalido.');
        }
        if (strlen($password) < 8 || strlen($password) > 72) {
            throw new McpToolException('invalid_password', 'A senha deve ter de 8 a 72 caracteres.');
        }
        if (($args['accept_terms'] ?? false) !== true) {
            throw new McpToolException('terms_not_accepted', 'O usuario precisa aceitar os termos de uso para criar a conta: ' . rtrim($this->siteUrl, '/') . '/termos');
        }
        if ($this->em->getRepository(User::class)->findOneBy(['email' => $email]) !== null) {
            throw new McpToolException('email_in_use', 'Ja existe uma conta com este e-mail. Use a ferramenta login.');
        }

        $user = new User();
        $user->setName($name);
        $user->setEmail($email);
        $user->setRoles(['ROLE_USER']);
        $user->setActive(true);
        $user->setMarketingConsent(($args['marketing_consent'] ?? false) === true);
        $user->setPassword($this->hasher->hashPassword($user, $password));

        $wallet = new Wallet();
        $wallet->setUser($user);
        $wallet->setBalanceCents(0);

        try {
            $this->em->persist($user);
            $this->em->persist($wallet);
            $this->em->flush();
        } catch (UniqueConstraintViolationException) {
            throw new McpToolException('email_in_use', 'Ja existe uma conta com este e-mail. Use a ferramenta login.');
        }

        try {
            $this->bus->dispatch(new SendWelcomeEmailMessage($user->getId()));
        } catch (\Throwable) {
            // o e-mail de boas-vindas nao pode impedir o cadastro
        }

        return [
            'user_id' => $user->getId(),
            'email' => $email,
            'balance_brl' => 0,
            'api_token' => $this->issueToken($user),
            'token_note' => 'Guarde o api_token: ele aparece so agora e da acesso a conta. Envie em Authorization: Bearer <token> ou no argumento api_token.',
            'next_step' => 'Use add_balance para gerar um Pix de recarga.',
        ];
    }

    /**
     * @param array<string, mixed> $args
     * @return array<string, mixed>
     */
    private function login(array $args, string $ip): array
    {
        $email = mb_strtolower($this->text($args['email'] ?? null, 180));
        $password = is_string($args['password'] ?? null) ? $args['password'] : '';

        if (!$this->limiter->allow('login_ip', $ip, 20, 900) || !$this->limiter->allow('login_email', $email, 5, 900)) {
            throw new McpToolException('rate_limited', 'Muitas tentativas de login. Aguarde 15 minutos.');
        }

        $user = $email === '' ? null : $this->em->getRepository(User::class)->findOneBy(['email' => $email]);
        if (!$user instanceof User || !$user->isActive() || $password === '' || !$this->hasher->isPasswordValid($user, $password)) {
            throw new McpToolException('invalid_credentials', 'E-mail ou senha incorretos.');
        }

        $this->limiter->forget('login_email', $email);
        $wallet = $this->wallets->findOneByUser($user);

        return [
            'user_id' => $user->getId(),
            'name' => $user->getName(),
            'balance_brl' => ($wallet?->getBalanceCents() ?? 0) / 100,
            'api_token' => $this->issueToken($user),
            'token_note' => 'Guarde o api_token: ele aparece so agora e da acesso a conta. Envie em Authorization: Bearer <token> ou no argumento api_token.',
        ];
    }

    /**
     * @param array<string, mixed> $args
     * @return array<string, mixed>
     */
    private function getBalance(array $args, ?string $bearer): array
    {
        $user = $this->authenticate($args, $bearer);
        $wallet = $this->wallets->findOneByUser($user);
        $cents = $wallet?->getBalanceCents() ?? 0;

        return ['name' => $user->getName(), 'email' => $user->getEmail(), 'balance_brl' => $cents / 100, 'balance_cents' => $cents];
    }

    /**
     * @param array<string, mixed> $args
     * @return array<string, mixed>
     */
    private function addBalance(array $args, ?string $bearer): array
    {
        $user = $this->authenticate($args, $bearer);
        if (!$this->limiter->allow('deposit_user', (string) $user->getId(), 5, 3600)) {
            throw new McpToolException('rate_limited', 'Limite de recargas por hora atingido. Tente novamente mais tarde.');
        }

        $amountCents = $this->parseAmountCents($args['amount_brl'] ?? null);
        if ($amountCents < self::MIN_DEPOSIT_CENTS || $amountCents > self::MAX_DEPOSIT_CENTS) {
            throw new McpToolException('invalid_amount', 'O valor da recarga deve ficar entre R$ 10,00 e R$ 1.000,00.');
        }

        $cpf = preg_replace('/\D/', '', $this->text($args['cpf'] ?? null, 20)) ?? '';
        if (strlen($cpf) !== 11) {
            throw new McpToolException('invalid_cpf', 'Informe o CPF com 11 digitos. Ele serve so para emitir a cobranca e nao e salvo.');
        }

        $phone = preg_replace('/\D/', '', $this->text($args['phone'] ?? null, 25)) ?? '';
        if (in_array(strlen($phone), [12, 13], true) && str_starts_with($phone, '55')) {
            $phone = substr($phone, 2);
        }
        if (!in_array(strlen($phone), [10, 11], true)) {
            throw new McpToolException('invalid_phone', 'Informe o telefone com DDD (10 ou 11 digitos).');
        }

        $slug = $this->resolveGatewaySlug();
        if ($slug === null) {
            throw new McpToolException('payment_unavailable', 'Pagamento indisponivel no momento. Tente novamente mais tarde.');
        }

        try {
            $gateway = $this->gatewayLoader->load($slug);
        } catch (\InvalidArgumentException|\RuntimeException) {
            throw new McpToolException('payment_unavailable', 'Pagamento indisponivel no momento. Tente novamente mais tarde.');
        }

        try {
            $payment = $gateway->createDeposit($user, $amountCents, Payment::METHOD_PIX, $cpf, '+55' . $phone);
        } catch (GatewayException $e) {
            $context = $e->getContext();
            $this->logger->warning('MCP: falha ao criar cobranca.', [
                'gateway' => $slug,
                'reason' => $context['reason'] ?? 'gateway_error',
                'http_status' => $context['http_status'] ?? null,
            ]);

            throw match ($context['reason'] ?? null) {
                'cpf_required', 'cpf_invalid' => new McpToolException('invalid_cpf', 'CPF invalido. Confira os 11 digitos.'),
                default => new McpToolException('payment_failed', 'Nao foi possivel gerar a cobranca agora. Confira check_deposit antes de tentar de novo para nao duplicar.'),
            };
        }

        try {
            $user->setPhone($phone);
            $this->em->flush();
        } catch (\Throwable) {
            // telefone salvo em melhor esforco
        }

        $fee = $payment->getFeeCents();
        $site = rtrim($this->siteUrl, '/');

        return [
            'payment_id' => $payment->getId(),
            'status' => $payment->getStatus(),
            'method' => 'pix',
            'amount_brl' => $payment->getAmountCents() / 100,
            'gateway_fee_brl' => $fee / 100,
            'credited_after_payment_brl' => ($payment->getAmountCents() - $fee) / 100,
            'pix_copy_and_paste' => $payment->getPixCode(),
            'pix_page_url' => $site . '/wallet/deposit?pix=' . $payment->getId(),
            'next_step' => $payment->getPixCode() === null
                ? 'O codigo Pix ainda nao ficou disponivel. Abra pix_page_url logado no site ou chame check_deposit em instantes.'
                : 'Pague o Pix copia e cola no app do banco e use check_deposit ate o status ficar approved.',
        ];
    }

    /**
     * @param array<string, mixed> $args
     * @return array<string, mixed>
     */
    private function checkDeposit(array $args, ?string $bearer): array
    {
        $user = $this->authenticate($args, $bearer);
        $id = filter_var($args['payment_id'] ?? null, FILTER_VALIDATE_INT);
        $payment = $id === false ? null : $this->payments->find($id);

        if (!$payment instanceof Payment || $payment->getUser()->getId() !== $user->getId()) {
            throw new McpToolException('payment_not_found', 'Recarga nao encontrada nesta conta.');
        }

        $wallet = $this->wallets->findOneByUser($user);

        return [
            'payment_id' => $payment->getId(),
            'status' => $payment->getStatus(),
            'credited' => $payment->getStatus() === Payment::STATUS_APPROVED,
            'amount_brl' => $payment->getAmountCents() / 100,
            'balance_brl' => ($wallet?->getBalanceCents() ?? 0) / 100,
        ];
    }

    /**
     * @param array<string, mixed> $args
     * @return array<string, mixed>
     */
    private function quoteOrder(array $args, ?string $bearer): array
    {
        $service = $this->requireService($args['service_id'] ?? null);
        $quantity = $this->requireQuantity($service, $args['quantity'] ?? null);
        $amountCents = $service->calculatePriceCents($quantity);

        $quote = [
            'service_id' => $service->getId(),
            'service' => $service->getName(),
            'quantity' => $quantity,
            'price_per_1000_brl' => $service->getPricePerThousandCents() / 100,
            'total_brl' => $amountCents / 100,
            'currency' => 'BRL',
        ];

        if (isset($args['link'])) {
            $quote['link'] = $this->requireLink($args['link']);
        }

        try {
            $user = $this->authenticate($args, $bearer);
            $balance = ($this->wallets->findOneByUser($user)?->getBalanceCents() ?? 0);
            $quote['balance_brl'] = $balance / 100;
            $quote['sufficient_balance'] = $balance >= $amountCents;
        } catch (McpToolException) {
            // cotacao publica: sem token, nao informa saldo
        }

        return $quote;
    }

    /**
     * @param array<string, mixed> $args
     * @return array<string, mixed>
     */
    private function createOrder(array $args, ?string $bearer): array
    {
        $user = $this->authenticate($args, $bearer);
        $service = $this->requireService($args['service_id'] ?? null);
        $quantity = $this->requireQuantity($service, $args['quantity'] ?? null);
        $target = $this->requireLink($args['link'] ?? null);
        $amountCents = $service->calculatePriceCents($quantity);

        if (($args['confirm'] ?? false) !== true) {
            throw new McpToolException(
                'confirmation_required',
                'Mostre o resumo ao usuario e so chame create_order de novo com confirm=true depois que ele confirmar.',
                ['order' => [
                    'service_id' => $service->getId(),
                    'service' => $service->getName(),
                    'quantity' => $quantity,
                    'link' => $target,
                    'total_brl' => $amountCents / 100,
                ]],
            );
        }

        $userKey = (string) $user->getId();
        if (!$this->limiter->allow('order_user', $userKey, 30, 600)) {
            throw new McpToolException('rate_limited', 'Limite de pedidos atingido. Aguarde alguns minutos.');
        }

        $dupKey = $userKey . '|' . $service->getId() . '|' . $quantity . '|' . $target;
        if (!$this->limiter->allow('order_dup', $dupKey, 1, 120)) {
            throw new McpToolException('duplicate_recent_order', 'Um pedido identico foi enviado ha menos de 2 minutos. Use get_order para conferir antes de repetir.');
        }

        $slug = $service->getProviderSlug();
        if (!$slug || !$this->registry->has($slug)) {
            $this->limiter->forget('order_dup', $dupKey);
            throw new McpToolException('provider_unavailable', 'Servico temporariamente indisponivel.');
        }

        $wallet = $this->wallets->findOneByUser($user);
        if ($wallet === null || $wallet->getBalanceCents() < $amountCents) {
            $this->limiter->forget('order_dup', $dupKey);
            throw new McpToolException('insufficient_balance', 'Saldo insuficiente. Use add_balance para recarregar.', [
                'required_brl' => $amountCents / 100,
                'balance_brl' => ($wallet?->getBalanceCents() ?? 0) / 100,
            ]);
        }

        $order = new Order();
        $order->setUser($user);
        $order->setService($service);
        $order->setQuantity($quantity);
        $order->setTargetUrl($target);
        $order->setAmountCents($amountCents);
        $order->setStatus(Order::STATUS_PENDING);

        try {
            $this->em->wrapInTransaction(function () use ($wallet, $amountCents, $order): void {
                $this->em->refresh($wallet, LockMode::PESSIMISTIC_WRITE);
                $wallet->debit($amountCents);
                $this->em->persist($order);
                $this->em->persist($wallet);
            });
        } catch (\DomainException) {
            $this->limiter->forget('order_dup', $dupKey);
            throw new McpToolException('insufficient_balance', 'Saldo insuficiente. Use add_balance para recarregar.');
        }

        $started = (int) round(microtime(true) * 1000);

        try {
            $provider = $this->registry->get($slug);
            $externalId = $provider->addOrder($service->getExternalServiceId(), $order->getTargetUrl(), $order->getQuantity());
        } catch (ProviderBusinessException $e) {
            $reason = mb_substr($e->getMessage(), 0, 200);
            $refunded = $this->refund($order->getId(), $wallet->getId(), $amountCents, $reason);
            $this->limiter->forget('order_dup', $dupKey);

            throw new McpToolException(
                'provider_rejected_order',
                'O provedor recusou o pedido: ' . $reason . ($refunded ? ' O valor voltou ao saldo.' : ' Nao foi possivel devolver o saldo automaticamente; fale com o suporte.'),
                ['order_id' => $order->getId(), 'refunded' => $refunded],
            );
        } catch (\Throwable $e) {
            $this->logger->error('MCP: falha ao enviar pedido ao provedor.', [
                'order_id' => $order->getId(),
                'provider' => $slug,
                'exception' => $e::class,
            ]);
            $refunded = $this->refund($order->getId(), $wallet->getId(), $amountCents, 'falha de comunicacao com o provedor');
            $this->limiter->forget('order_dup', $dupKey);

            throw new McpToolException(
                'provider_communication_failed',
                'Falha ao falar com o provedor.' . ($refunded ? ' O valor voltou ao saldo.' : ' Nao foi possivel devolver o saldo automaticamente; fale com o suporte.'),
                ['order_id' => $order->getId(), 'refunded' => $refunded],
            );
        }

        $elapsed = (int) round(microtime(true) * 1000) - $started;
        $order->setExternalOrderId($externalId);
        $order->setStatus(Order::STATUS_PROCESSING);
        $this->em->persist(
            (new OrderLog())
                ->setOrder($order)
                ->setProvider($slug)
                ->setAction(OrderLog::ACTION_ADD)
                ->setHttpStatus(200)
                ->setResponseBody(['order' => $externalId])
                ->setErrorMessage(null)
                ->setElapsedMs($elapsed)
                ->setContext(['via' => 'mcp'])
                ->setRetryCount(0)
        );
        $this->em->flush();

        try {
            $this->bus->dispatch(new SyncOrderStatusMessage($order->getId()), [new DelayStamp(120_000)]);
        } catch (\Throwable $e) {
            $this->logger->warning('MCP: nao foi possivel agendar a sincronizacao do pedido.', ['order_id' => $order->getId()]);
        }

        return [
            'order_id' => $order->getId(),
            'status' => $order->getStatus(),
            'service' => $service->getName(),
            'quantity' => $quantity,
            'link' => $target,
            'total_brl' => $amountCents / 100,
            'balance_brl' => $wallet->getBalanceCents() / 100,
            'next_step' => 'Acompanhe com get_order.',
        ];
    }

    /**
     * @param array<string, mixed> $args
     * @return array<string, mixed>
     */
    private function getOrder(array $args, ?string $bearer): array
    {
        $user = $this->authenticate($args, $bearer);
        $id = filter_var($args['order_id'] ?? null, FILTER_VALIDATE_INT);
        $order = $id === false ? null : $this->em->find(Order::class, $id);

        if (!$order instanceof Order || $order->getUser()->getId() !== $user->getId()) {
            throw new McpToolException('order_not_found', 'Pedido nao encontrado nesta conta.');
        }

        return [
            'order_id' => $order->getId(),
            'status' => $order->getStatus(),
            'service' => $order->getService()->getName(),
            'quantity' => $order->getQuantity(),
            'link' => $order->getTargetUrl(),
            'total_brl' => $order->getAmountCents() / 100,
        ];
    }

    /**
     * @param array<string, mixed> $args
     */
    private function authenticate(array $args, ?string $bearer): User
    {
        $plain = $bearer ?? '';
        if ($plain === '' && is_string($args['api_token'] ?? null)) {
            $plain = trim($args['api_token']);
        }
        if ($plain === '') {
            throw new McpToolException('authentication_required', 'Autenticacao necessaria. Use login ou register_account para obter um api_token e envie-o em Authorization: Bearer <token> ou no argumento api_token.');
        }

        $token = $this->tokens->findActiveByHash(ApiToken::hash($plain));
        if ($token === null) {
            throw new McpToolException('invalid_api_token', 'api_token invalido ou revogado. Use login para obter outro.');
        }

        $user = $token->getUser();
        if (!$user->isActive()) {
            throw new McpToolException('account_disabled', 'Conta desativada. Fale com o suporte.');
        }

        $token->markUsed();
        $this->em->flush();

        return $user;
    }

    private function issueToken(User $user): string
    {
        $plain = 'pulse_' . bin2hex(random_bytes(32));
        $this->em->persist(new ApiToken($user, 'MCP ' . date('Y-m-d H:i'), ApiToken::hash($plain)));
        $this->em->flush();

        return $plain;
    }

    private function text(mixed $value, int $max = 2048): string
    {
        return is_string($value) ? mb_substr(trim($value), 0, $max) : '';
    }

    private function parseAmountCents(mixed $value): int
    {
        if (is_int($value) || is_float($value)) {
            $raw = (string) $value;
        } elseif (is_string($value)) {
            $raw = trim($value);
        } else {
            throw new McpToolException('invalid_amount', 'Informe amount_brl como numero, por exemplo 25.50.');
        }

        $raw = str_replace(',', '.', (string) preg_replace('/^R\$\s*/i', '', $raw));
        if (preg_match('/^\d{1,7}(\.\d{1,2})?$/', $raw) !== 1) {
            throw new McpToolException('invalid_amount', 'Informe amount_brl como numero com ate 2 casas decimais, por exemplo 25.50.');
        }

        return (int) round(((float) $raw) * 100);
    }

    private function requireService(mixed $id): Service
    {
        $id = filter_var($id, FILTER_VALIDATE_INT);
        $service = $id === false ? null : $this->em->getRepository(Service::class)->find($id);
        if (!$service instanceof Service || !$service->isActive()) {
            throw new McpToolException('service_not_found', 'Servico nao encontrado ou inativo. Use list_services.');
        }

        return $service;
    }

    private function requireQuantity(Service $service, mixed $value): int
    {
        $quantity = filter_var($value, FILTER_VALIDATE_INT);
        if ($quantity === false || $quantity < $service->getMinQty() || $quantity > $service->getMaxQty()) {
            throw new McpToolException(
                'invalid_quantity',
                sprintf('Quantidade invalida. Este servico aceita de %d a %d.', $service->getMinQty(), $service->getMaxQty()),
                ['min_quantity' => $service->getMinQty(), 'max_quantity' => $service->getMaxQty()],
            );
        }

        return $quantity;
    }

    private function requireLink(mixed $value): string
    {
        $link = $this->text($value, 2048);
        $scheme = strtolower((string) parse_url($link, PHP_URL_SCHEME));
        if ($link === '' || filter_var($link, FILTER_VALIDATE_URL) === false || !in_array($scheme, ['http', 'https'], true)) {
            throw new McpToolException('invalid_link', 'Informe um link publico valido (http ou https) do perfil ou da publicacao.');
        }

        return $link;
    }

    private function resolveGatewaySlug(): ?string
    {
        $active = $this->credentials->findAllActiveByType(ProviderCredential::TYPE_PAYMENT);
        foreach (['asaas', 'mercadopago', 'pagbank'] as $preferred) {
            if (isset($active[$preferred])) {
                return $preferred;
            }
        }

        $first = array_key_first($active);

        return is_string($first) ? $first : null;
    }

    private function refund(?int $orderId, ?int $walletId, int $amountCents, string $reason): bool
    {
        if ($orderId === null || $walletId === null) {
            return false;
        }

        $connection = $this->em->getConnection();

        try {
            $connection->beginTransaction();
            $connection->executeStatement(
                'UPDATE wallets SET balance_cents = balance_cents + :amount WHERE id = :id',
                ['amount' => $amountCents, 'id' => $walletId]
            );
            $connection->executeStatement(
                "UPDATE orders SET status = 'cancelled', updated_at = NOW() WHERE id = :id",
                ['id' => $orderId]
            );
            $balance = (int) $connection->fetchOne('SELECT balance_cents FROM wallets WHERE id = :id', ['id' => $walletId]);
            $connection->executeStatement(
                'INSERT INTO wallet_transactions (wallet_id, type, amount_cents, balance_after_cents, description, created_at) VALUES (:wallet_id, :type, :amount, :balance_after, :description, NOW())',
                [
                    'wallet_id' => $walletId,
                    'type' => TransactionType::REFUND->value,
                    'amount' => $amountCents,
                    'balance_after' => $balance,
                    'description' => sprintf('Reembolso automatico - pedido MCP #%d nao enviado ao provedor (%s)', $orderId, mb_substr($reason, 0, 150)),
                ]
            );
            $connection->commit();

            return true;
        } catch (\Throwable $e) {
            if ($connection->isTransactionActive()) {
                $connection->rollBack();
            }
            $this->logger->critical('MCP: falha critica no reembolso.', ['order_id' => $orderId, 'exception' => $e::class]);

            return false;
        }
    }
}
