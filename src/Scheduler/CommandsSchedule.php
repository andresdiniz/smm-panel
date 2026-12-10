<?php

declare(strict_types=1);

namespace App\Scheduler;

use Symfony\Component\Console\Messenger\RunCommandMessage;
use Symfony\Component\Scheduler\Attribute\AsSchedule;
use Symfony\Component\Scheduler\RecurringMessage;
use Symfony\Component\Scheduler\Schedule;
use Symfony\Component\Scheduler\ScheduleProviderInterface;
use Symfony\Contracts\Cache\CacheInterface;

/**
 * Agenda de comandos de console (transport `scheduler_commands`).
 *
 * Fica separada do schedule `main`, que concentra os AsCronTask existentes
 * (reconciliacao de pagamentos, sync de pedidos e relatorio diario).
 *
 * Nao agendados de proposito:
 *  - smm:billing:reconcile e smm:orders:sync-stale: ja cobertos por
 *    ReconcilePaymentsSchedule e SyncOrdersSchedule (rodariam em duplicidade);
 *  - smm:finance:daily-report: so imprime no console; o e-mail diario sai de DailyReportSchedule;
 *  - app:sync-order-status: debug manual;
 *  - app:push:generate-vapid e app:test-emails: utilitarios;
 *  - app:sync-services --deactivate-missing: execucao manual, apos conferir o --dry-run.
 *
 * O worker precisa consumir o transport:
 *   php bin/console messenger:consume scheduler_main scheduler_commands orders_high orders_medium orders_low
 */
#[AsSchedule('commands')]
final class CommandsSchedule implements ScheduleProviderInterface
{
    public function __construct(private readonly CacheInterface $cache) {}

    public function getSchedule(): Schedule
    {
        $timezone = new \DateTimeZone('America/Sao_Paulo');

        return (new Schedule())
            ->stateful($this->cache)
            // Catalogo de IA e sitemap de servicos (a descricao do comando pede execucao horaria).
            ->add(RecurringMessage::every('1 hour', new RunCommandMessage('app:seo:refresh-services --no-interaction')))
            // sitemap.xml (paginas + blog) e robots.txt: servicos e posts mudam, entao regenera 1x por dia as 03:00 de Sao Paulo.
            ->add(RecurringMessage::cron(
                '0 3 * * *',
                new RunCommandMessage('app:seo:generate-sitemap-robots --no-interaction'),
                $timezone,
            ))
            // Limites dos servicos nos providers: enfileira SyncServicesMessage em orders_low.
            ->add(RecurringMessage::every('30 minutes', new RunCommandMessage('smm:services:sync-async --no-interaction')))
            // Extrato real do Asaas (recebimentos, tarifas, SMS): reimporta os ultimos 3 dias a cada hora.
            // E idempotente (lancamentos ja importados sao ignorados). O backfill inicial e manual:
            //   php bin/console app:asaas:sync-ledger --days=60
            // throwOnFailure=false: uma falha da API do Asaas nao deve gerar retries do Messenger.
            ->add(RecurringMessage::every(
                '1 hour',
                new RunCommandMessage('app:asaas:sync-ledger --days=3 --no-interaction', throwOnFailure: false),
            ))
            // Cotacoes e recalculo do preco de TODOS os servicos, 06:00 de Sao Paulo (antes do relatorio das 07:00).
            // throwOnFailure=false: falhas parciais por servico nao devem gerar retries do Messenger.
            ->add(RecurringMessage::cron(
                '0 6 * * *',
                new RunCommandMessage('app:currency:update-prices --no-interaction', throwOnFailure: false),
                $timezone,
            ));
    }
}
