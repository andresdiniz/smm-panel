# API v1

Autentique todas as requisições com:

```http
Authorization: Bearer SUA_CHAVE_DE_API
```

## Endpoints

- `GET /api/v1/me` — saldo e dados da conta.
- `GET /api/v1/services` — serviços ativos, preços e limites.
- `POST /api/v1/orders/quote` — cotação sem criar pedido.
- `POST /api/v1/orders` — cria e envia o pedido ao provedor.
- `GET /api/v1/orders/{id}` — consulta um pedido.

## Cotação

```bash
curl -X POST https://SEU_DOMINIO/api/v1/orders/quote \
  -H "Authorization: Bearer $API_KEY" \
  -H "Content-Type: application/json" \
  -d '{"service_id":1,"quantity":500,"link":"https://instagram.com/seu_perfil"}'
```

## Criar pedido

```bash
curl -X POST https://SEU_DOMINIO/api/v1/orders \
  -H "Authorization: Bearer $API_KEY" \
  -H "Content-Type: application/json" \
  -d '{"service_id":1,"quantity":500,"link":"https://instagram.com/seu_perfil"}'
```

## Migração

```bash
php bin/console doctrine:migrations:migrate
```

A chave completa é exibida apenas uma vez no momento da criação; no banco é armazenado apenas o hash SHA-256.
