<?php

declare(strict_types=1);

namespace App\Mcp;

use Psr\Log\LoggerInterface;

/**
 * Servidor MCP (Model Context Protocol) sem estado, sobre Streamable HTTP + JSON-RPC 2.0.
 * Implementa initialize, ping, tools/list e tools/call.
 */
final class McpServer
{
    public const VERSION = '1.0.0';
    public const SUPPORTED_VERSIONS = ['2025-11-25', '2025-06-18', '2025-03-26', '2024-11-05'];

    private const INSTRUCTIONS = 'PulseSMM vende servicos de crescimento para redes sociais (seguidores, curtidas, visualizacoes). '
        . 'Fluxo: list_services -> register_account ou login (devolve api_token) -> add_balance (Pix) -> check_deposit '
        . '-> quote_order -> create_order com confirm=true -> get_order. Envie o token em Authorization: Bearer <token> ou no argumento api_token. '
        . 'Nunca crie recargas nem pedidos sem a confirmacao explicita do usuario sobre servico, quantidade, link e valor. '
        . 'Criar conta exige que o proprio usuario aceite os termos de uso em ' . 'https://acheireviews.com.br/termos.';

    public function __construct(
        private readonly McpTools $tools,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * @return array<string, mixed>|list<array<string, mixed>>|null null quando nao ha nada a responder (notificacoes)
     */
    public function handle(mixed $payload, ?string $bearer, string $ip): ?array
    {
        if (is_array($payload) && $payload !== [] && array_is_list($payload)) {
            $responses = [];
            foreach (array_slice($payload, 0, 20) as $message) {
                $response = $this->handleOne($message, $bearer, $ip);
                if ($response !== null) {
                    $responses[] = $response;
                }
            }

            return $responses === [] ? null : $responses;
        }

        return $this->handleOne($payload, $bearer, $ip);
    }

    /**
     * @return array<string, mixed>|null
     */
    private function handleOne(mixed $message, ?string $bearer, string $ip): ?array
    {
        if (!is_array($message)) {
            return $this->error(null, -32600, 'Invalid Request');
        }

        $hasId = array_key_exists('id', $message);
        $id = $hasId && (is_int($message['id']) || is_string($message['id'])) ? $message['id'] : null;
        $method = $message['method'] ?? null;

        if (!is_string($method)) {
            return isset($message['result']) || isset($message['error'])
                ? null
                : $this->error($id, -32600, 'Invalid Request');
        }

        if (($message['jsonrpc'] ?? null) !== '2.0') {
            return $this->error($id, -32600, 'Invalid Request');
        }

        if (!$hasId) {
            return null;
        }

        $params = is_array($message['params'] ?? null) ? $message['params'] : [];

        try {
            $result = match ($method) {
                'initialize' => $this->initialize($params),
                'ping' => new \stdClass(),
                'tools/list' => ['tools' => $this->tools->definitions()],
                'tools/call' => $this->callTool($params, $bearer, $ip),
                default => throw new \BadMethodCallException('Method not found: ' . $method),
            };
        } catch (\BadMethodCallException $e) {
            return $this->error($id, -32601, $e->getMessage());
        } catch (\InvalidArgumentException $e) {
            return $this->error($id, -32602, $e->getMessage());
        } catch (\Throwable $e) {
            $this->logger->error('MCP: erro interno.', [
                'method' => $method,
                'exception' => $e::class,
                'at' => $e->getFile() . ':' . $e->getLine(),
            ]);

            return $this->error($id, -32603, 'Internal error');
        }

        return ['jsonrpc' => '2.0', 'id' => $id, 'result' => $result];
    }

    /**
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    private function initialize(array $params): array
    {
        $requested = $params['protocolVersion'] ?? null;
        $version = is_string($requested) && in_array($requested, self::SUPPORTED_VERSIONS, true)
            ? $requested
            : self::SUPPORTED_VERSIONS[0];

        return [
            'protocolVersion' => $version,
            'capabilities' => ['tools' => ['listChanged' => false]],
            'serverInfo' => ['name' => 'pulsesmm', 'title' => 'PulseSMM', 'version' => self::VERSION],
            'instructions' => self::INSTRUCTIONS,
        ];
    }

    /**
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    private function callTool(array $params, ?string $bearer, string $ip): array
    {
        $name = $params['name'] ?? null;
        $arguments = $params['arguments'] ?? [];

        if (!is_string($name) || $name === '') {
            throw new \InvalidArgumentException('O parametro name e obrigatorio.');
        }
        if (!is_array($arguments)) {
            throw new \InvalidArgumentException('O parametro arguments deve ser um objeto.');
        }
        if (!$this->tools->has($name)) {
            throw new \InvalidArgumentException('Ferramenta desconhecida: ' . $name);
        }

        $outcome = $this->tools->call($name, $arguments, $bearer, $ip);
        $text = json_encode(
            $outcome['data'],
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT | JSON_INVALID_UTF8_SUBSTITUTE
        );

        return [
            'content' => [['type' => 'text', 'text' => $text === false ? '{}' : $text]],
            'structuredContent' => $outcome['data'],
            'isError' => $outcome['isError'],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function error(string|int|null $id, int $code, string $message): array
    {
        return ['jsonrpc' => '2.0', 'id' => $id, 'error' => ['code' => $code, 'message' => $message]];
    }
}
