<?php

declare(strict_types=1);

namespace App\Controller\Mcp;

use App\Mcp\McpServer;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Endpoint MCP (Streamable HTTP): POST /mcp com JSON-RPC 2.0.
 * Sem sessao e sem cookies; a autenticacao das ferramentas usa Bearer ou api_token.
 */
final class McpController extends AbstractController
{
    private const MAX_BODY_BYTES = 65536;
    private const JSON_FLAGS = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE;

    public function __construct(private readonly McpServer $server)
    {
    }

    #[Route('/mcp', name: 'mcp_endpoint', methods: ['POST'])]
    public function post(Request $request): Response
    {
        $raw = $request->getContent();
        if (strlen($raw) > self::MAX_BODY_BYTES) {
            return $this->respond(['jsonrpc' => '2.0', 'id' => null, 'error' => ['code' => -32600, 'message' => 'Request too large']], 413);
        }

        $payload = json_decode($raw, true);
        if (json_last_error() !== JSON_ERROR_NONE) {
            return $this->respond(['jsonrpc' => '2.0', 'id' => null, 'error' => ['code' => -32700, 'message' => 'Parse error']], 400);
        }

        $header = (string) $request->headers->get('Authorization', '');
        $bearer = preg_match('/^Bearer\s+(\S+)$/i', $header, $matches) === 1 ? $matches[1] : null;

        $result = $this->server->handle($payload, $bearer, $request->getClientIp() ?? 'unknown');
        if ($result === null) {
            return $this->cors(new Response('', 202));
        }

        return $this->respond($result, 200);
    }

    #[Route('/mcp', name: 'mcp_preflight', methods: ['OPTIONS'])]
    public function preflight(): Response
    {
        return $this->cors(new Response('', 204));
    }

    #[Route('/mcp', name: 'mcp_unsupported', methods: ['GET', 'DELETE'])]
    public function unsupported(): Response
    {
        $response = new Response('Use POST com JSON-RPC 2.0. Detalhes em /mcp/server-card.', 405, ['Allow' => 'POST, OPTIONS']);

        return $this->cors($response);
    }

    /**
     * @param array<mixed> $payload
     */
    private function respond(array $payload, int $status): Response
    {
        $response = new Response(json_encode($payload, self::JSON_FLAGS) ?: '{}', $status, ['Content-Type' => 'application/json']);
        $response->headers->set('Cache-Control', 'no-store');

        return $this->cors($response);
    }

    private function cors(Response $response): Response
    {
        $response->headers->set('Access-Control-Allow-Origin', '*');
        $response->headers->set('Access-Control-Allow-Methods', 'POST, OPTIONS');
        $response->headers->set('Access-Control-Allow-Headers', 'Content-Type, Authorization, Accept, Mcp-Session-Id, MCP-Protocol-Version');
        $response->headers->set('Access-Control-Max-Age', '86400');

        return $response;
    }
}
