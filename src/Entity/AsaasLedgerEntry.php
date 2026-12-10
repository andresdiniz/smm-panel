<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

/**
 * Lançamento do extrato real da conta Asaas (GET /v3/financialTransactions).
 * As linhas são gravadas por App\Billing\Ledger\AsaasLedgerSyncService; esta entidade só mapeia a tabela.
 * value_cents tem sinal: positivo entra no saldo, negativo sai (tarifas, SMS, transferências).
 */
#[ORM\Entity]
#[ORM\Table(name: 'asaas_ledger_entries')]
#[ORM\UniqueConstraint(name: 'uniq_asaas_ledger_asaas_id', columns: ['asaas_id'])]
#[ORM\Index(columns: ['entry_date'], name: 'idx_asaas_ledger_date')]
#[ORM\Index(columns: ['payment_external_id'], name: 'idx_asaas_ledger_payment')]
class AsaasLedgerEntry
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: 'bigint')]
    private ?int $id = null;

    #[ORM\Column(name: 'asaas_id', length: 64)]
    private string $asaasId = '';

    #[ORM\Column(name: 'entry_type', length: 80)]
    private string $entryType = '';

    #[ORM\Column(name: 'value_cents', type: 'bigint')]
    private int $valueCents = 0;

    #[ORM\Column(name: 'balance_cents', type: 'bigint', nullable: true)]
    private ?int $balanceCents = null;

    #[ORM\Column(name: 'entry_date', type: 'date_immutable')]
    private \DateTimeImmutable $entryDate;

    #[ORM\Column(length: 255, nullable: true)]
    private ?string $description = null;

    #[ORM\Column(name: 'payment_external_id', length: 64, nullable: true)]
    private ?string $paymentExternalId = null;

    #[ORM\Column(name: 'imported_at', type: 'datetime_immutable')]
    private \DateTimeImmutable $importedAt;

    public function __construct()
    {
        $this->entryDate = new \DateTimeImmutable('today');
        $this->importedAt = new \DateTimeImmutable();
    }

    public function getId(): ?int { return $this->id; }
    public function getAsaasId(): string { return $this->asaasId; }
    public function getEntryType(): string { return $this->entryType; }
    public function getValueCents(): int { return $this->valueCents; }
    public function getBalanceCents(): ?int { return $this->balanceCents; }
    public function getEntryDate(): \DateTimeImmutable { return $this->entryDate; }
    public function getDescription(): ?string { return $this->description; }
    public function getPaymentExternalId(): ?string { return $this->paymentExternalId; }
    public function getImportedAt(): \DateTimeImmutable { return $this->importedAt; }
}
