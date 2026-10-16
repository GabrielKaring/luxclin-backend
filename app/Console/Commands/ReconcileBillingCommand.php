<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Billing\BillingReconciliationService;
use Illuminate\Console\Command;

class ReconcileBillingCommand extends Command
{
    protected $signature = 'billing:reconcile';

    protected $description = 'Confere no gateway de pagamento os checkouts pendentes (ativa o que foi pago sem webhook) e as assinaturas pagas vigentes (grava o cancelamento feito lá, aplica a renovação paga que ficou sem webhook e alerta o operador sobre cliente, valor, cancelamento ou renovação divergentes)';

    public function handle(BillingReconciliationService $reconciliation): int
    {
        $report = $reconciliation->run();

        foreach ($report->entries as $entry) {
            $this->components->twoColumnDetail("{$entry->clinicId} {$entry->gatewayId}", $entry->outcome->value);
        }

        if ($report->failedGatewayIds !== []) {
            $this->components->error(sprintf('A reconciliação falhou em %d item(ns), ver log.', count($report->failedGatewayIds)));

            return self::FAILURE;
        }

        $this->components->info(sprintf('%d item(ns) com mudança ou divergência.', count($report->entries)));

        return self::SUCCESS;
    }
}
