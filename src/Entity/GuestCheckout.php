<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

/**
 * Dados de um pedido iniciado sem sessao. O pedido real so existe depois do
 * pagamento Pix ser confirmado.
 */
#[ORM\Entity]
#[ORM\Table(name: 'guest_checkouts')]
#[ORM\HasLifecycleCallbacks]
class GuestCheckout
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false)]
    private User $user;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false)]
    private Service $service;

    #[ORM\OneToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?Order $order = null;

    #[ORM\Column(length: 512)]
    private string $targetUrl;

    #[ORM\Column]
    private int $quantity;

    #[ORM\Column(type: 'bigint')]
    private int $amountCents;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    #[ORM\PrePersist]
    public function onPrePersist(): void
    {
        $this->createdAt = new \DateTimeImmutable();
    }

    public function getId(): ?int { return $this->id; }
    public function getUser(): User { return $this->user; }
    public function setUser(User $user): static { $this->user = $user; return $this; }
    public function getService(): Service { return $this->service; }
    public function setService(Service $service): static { $this->service = $service; return $this; }
    public function getOrder(): ?Order { return $this->order; }
    public function setOrder(?Order $order): static { $this->order = $order; return $this; }
    public function getTargetUrl(): string { return $this->targetUrl; }
    public function setTargetUrl(string $targetUrl): static { $this->targetUrl = $targetUrl; return $this; }
    public function getQuantity(): int { return $this->quantity; }
    public function setQuantity(int $quantity): static { $this->quantity = $quantity; return $this; }
    public function getAmountCents(): int { return $this->amountCents; }
    public function setAmountCents(int $amountCents): static { $this->amountCents = $amountCents; return $this; }
    public function getCreatedAt(): \DateTimeImmutable { return $this->createdAt; }
}
