<?php

declare(strict_types=1);

namespace App\EventListener;

use App\Entity\User;
use Doctrine\DBAL\Connection;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;

/**
 * Grava em admin_audit_logs toda requisição de escrita feita por um admin em /admin.
 *
 * Registra quem, quando, de onde (IP), qual rota e os campos enviados (sem senhas e tokens).
 * O status HTTP mostra o resultado: 3xx costuma ser redirecionamento após o processamento.
 * A gravação nunca interrompe a resposta: em caso de erro, só gera um log.
 */
#[AsEventListener(event: KernelEvents::RESPONSE)]
final class AdminAuditListener
{
    private const SAFE_METHODS = ['GET', 'HEAD', 'OPTIONS'];
    private const SENSITIVE_KEY = '/pass|token|secret|key|authorization/i';
    private const MAX_VALUE_LENGTH = 200;
    private const MAX_PAYLOAD_LENGTH = 8000;

    public function __construct(
        private readonly Connection $connection,
        private readonly TokenStorageInterface $tokens,
        private readonly LoggerInterface $logger,
    ) {
    }

    public function __invoke(ResponseEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }

        $request = $event->getRequest();
        if (in_array($request->getMethod(), self::SAFE_METHODS, true)) {
            return;
        }

        $path = $request->getPathInfo();
        if (!str_starts_with($path, '/admin')) {
            return;
        }

        $user = $this->tokens->getToken()?->getUser();
        if (!$user instanceof User || !in_array('ROLE_ADMIN', $user->getRoles(), true)) {
            return;
        }

        try {
            $data = $request->request->all();
            if ($data === [] && str_contains((string) $request->headers->get('Content-Type'), 'json')) {
                $decoded = json_decode($request->getContent(), true);
                $data = is_array($decoded) ? $decoded : [];
            }

            $payload = json_encode(
                $this->sanitize($data),
                JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR,
            );
            if ($payload === false || $payload === '[]') {
                $payload = null;
            } elseif (mb_strlen($payload) > self::MAX_PAYLOAD_LENGTH) {
                $payload = mb_substr($payload, 0, self::MAX_PAYLOAD_LENGTH);
            }

            $this->connection->insert('admin_audit_logs', [
                'created_at' => (new \DateTimeImmutable())->format('Y-m-d H:i:s'),
                'admin_id' => $user->getId(),
                'admin_email' => mb_substr($user->getUserIdentifier(), 0, 180),
                'http_method' => $request->getMethod(),
                'route' => mb_substr((string) $request->attributes->get('_route', ''), 0, 120) ?: null,
                'path' => mb_substr($path, 0, 255),
                'status_code' => $event->getResponse()->getStatusCode(),
                'ip' => $request->getClientIp(),
                'payload' => $payload,
            ]);
        } catch (\Throwable $e) {
            $this->logger->error('Falha ao gravar a auditoria do admin.', [
                'exception' => $e::class,
                'message' => $e->getMessage(),
            ]);
        }
    }

    /**
     * @param array<mixed> $data
     * @return array<mixed>
     */
    private function sanitize(array $data, int $depth = 0): array
    {
        $clean = [];
        foreach ($data as $key => $value) {
            if (is_string($key) && preg_match(self::SENSITIVE_KEY, $key) === 1) {
                continue;
            }

            if (is_array($value)) {
                $clean[$key] = $depth >= 2 ? '[...]' : $this->sanitize($value, $depth + 1);
            } elseif (is_scalar($value) || $value === null) {
                $clean[$key] = is_string($value) && mb_strlen($value) > self::MAX_VALUE_LENGTH
                    ? mb_substr($value, 0, self::MAX_VALUE_LENGTH).'...'
                    : $value;
            }
        }

        return $clean;
    }
}
