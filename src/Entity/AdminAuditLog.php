<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

/**
 * Registro das ações de escrita feitas no admin (POST, PUT, PATCH, DELETE em /admin).
 * As linhas são gravadas por App\EventListener\AdminAuditListener; esta entidade só mapeia a tabela.
 */
#[ORM\Entity]
#[ORM\Table(name: 'admin_audit_logs')]
#[ORM\Index(columns: ['created_at'], name: 'idx_admin_audit_created')]
class AdminAuditLog
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: 'bigint')]
    private ?int $id = null;

    #[ORM\Column(name: 'created_at', type: 'datetime_immutable')]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(name: 'admin_id', type: 'integer', nullable: true)]
    private ?int $adminId = null;

    #[ORM\Column(name: 'admin_email', length: 180)]
    private string $adminEmail = '';

    #[ORM\Column(name: 'http_method', length: 10)]
    private string $httpMethod = '';

    #[ORM\Column(length: 120, nullable: true)]
    private ?string $route = null;

    #[ORM\Column(length: 255)]
    private string $path = '';

    #[ORM\Column(name: 'status_code', type: 'smallint')]
    private int $statusCode = 0;

    #[ORM\Column(length: 45, nullable: true)]
    private ?string $ip = null;

    #[ORM\Column(type: 'text', nullable: true)]
    private ?string $payload = null;

    public function __construct()
    {
        $this->createdAt = new \DateTimeImmutable();
    }

    public function getId(): ?int { return $this->id; }
    public function getCreatedAt(): \DateTimeImmutable { return $this->createdAt; }
    public function getAdminId(): ?int { return $this->adminId; }
    public function getAdminEmail(): string { return $this->adminEmail; }
    public function getHttpMethod(): string { return $this->httpMethod; }
    public function getRoute(): ?string { return $this->route; }
    public function getPath(): string { return $this->path; }
    public function getStatusCode(): int { return $this->statusCode; }
    public function getIp(): ?string { return $this->ip; }
    public function getPayload(): ?string { return $this->payload; }
}
