<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\Clinic;
use App\Models\ClinicSubscription;
use App\Services\Billing\EntitlementService;
use App\Services\Clinic\ClinicAccessService;
use App\Support\Cnpj;
use Illuminate\Console\Command;

class SubscriptionStatusCommand extends Command
{
    protected $signature = 'billing:status';

    protected $description = 'Lista o plano efetivo de cada clínica, com a origem e o último dia da assinatura';

    public function handle(EntitlementService $entitlements, ClinicAccessService $access): int
    {
        $rows = [];

        foreach ($entitlements->overview() as [$clinic, $plan, $subscription]) {
            $rows[] = [
                $clinic->name,
                $clinic->document === null ? '—' : Cnpj::format($clinic->document),
                $access->accessWith($clinic, $subscription)->status->value,
                $plan->code->value,
                $plan->source?->value ?? 'sem assinatura',
                $plan->interval?->value ?? '—',
                $this->lastDay($clinic, $subscription),
                $plan->founder ? 'sim' : 'não',
            ];
        }

        if ($rows === []) {
            $this->components->info('Nenhuma clínica cadastrada.');

            return self::SUCCESS;
        }

        $this->table(['Clínica', 'CNPJ', 'Acesso', 'Plano', 'Origem', 'Ciclo', 'Até (fuso da clínica)', 'Fundadora'], $rows);

        return self::SUCCESS;
    }

    private function lastDay(Clinic $clinic, ?ClinicSubscription $subscription): string
    {
        if ($subscription === null) {
            return '—';
        }

        return $subscription->current_period_end?->copy()->setTimezone($clinic->timezone)->format('Y-m-d') ?? 'sem data de fim';
    }
}
