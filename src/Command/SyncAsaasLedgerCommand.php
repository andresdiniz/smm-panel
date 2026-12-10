<?php

declare(strict_types=1);

namespace App\Command;

use App\Billing\Ledger\AsaasLedgerReport;
use App\Billing\Ledger\AsaasLedgerSyncService;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(
    name: 'app:asaas:sync-ledger',
    description: 'Importa o extrato real do Asaas (recebimentos, tarifas, SMS) e mostra o custo dos últimos 30 dias.'
)]
final class SyncAsaasLedgerCommand extends Command
{
    public function __construct(
        private readonly AsaasLedgerSyncService $sync,
        private readonly AsaasLedgerReport $report,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('days', null, InputOption::VALUE_REQUIRED, 'Quantos dias para trás importar.', '35');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $days = max(1, min(365, (int) $input->getOption('days')));
        $today = new \DateTimeImmutable('today');

        try {
            $imported = $this->sync->sync($today->modify('-' . $days . ' days'), $today);
        } catch (\Throwable $e) {
            $output->writeln('<error>Falha ao importar o extrato do Asaas: ' . $e->getMessage() . '</error>');

            return Command::FAILURE;
        }

        $output->writeln(sprintf('<info>%d lançamentos novos importados (últimos %d dias).</info>', $imported, $days));

        $summary = $this->report->summary($today->modify('-29 days'), $today->modify('+1 day'));
        $output->writeln(sprintf(
            'Recebido (30 dias): R$ %s em %d cobranças | Custo total: R$ %s',
            number_format($summary['received'] / 100, 2, ',', '.'),
            $summary['received_count'],
            number_format($summary['fees'] / 100, 2, ',', '.'),
        ));

        foreach ($summary['fees_by_type'] as $type => $cents) {
            $output->writeln(sprintf(
                '  %-45s R$ %s',
                AsaasLedgerReport::LABELS[$type] ?? $type,
                number_format($cents / 100, 2, ',', '.'),
            ));
        }

        return Command::SUCCESS;
    }
}
