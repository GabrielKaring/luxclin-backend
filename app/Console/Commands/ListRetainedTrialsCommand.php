<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\Clinic;
use App\Services\Clinic\ClinicTrialService;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;

class ListRetainedTrialsCommand extends Command
{
    protected $signature = 'clinic:retained-trials';

    protected $description = 'Lista as clínicas com teste vencido retidas por não terem owner nem admin ativo que receba o aviso de eliminação';

    public function handle(ClinicTrialService $trials): int
    {
        $clinics = $trials->retainedForLackOfRecipient(CarbonImmutable::now());

        if ($clinics === []) {
            $this->components->info('Nenhuma clínica retida.');

            return self::SUCCESS;
        }

        $this->table(
            ['Clínica', 'Nome', 'Fim do teste (UTC)', 'Eliminação prevista sem retenção (UTC)'],
            array_map(fn (Clinic $clinic): array => [
                $clinic->id,
                $clinic->name,
                $clinic->trial_ends_at?->copy()->utc()->format('d/m/Y H:i'),
                $trials->accessOf($clinic)->deletionAt?->copy()->utc()->format('d/m/Y H:i'),
            ], $clinics),
        );

        $this->components->warn(sprintf(
            '%d clínica(s) retida(s). Sem aviso entregue nenhuma é eliminada: converta, ou dê a ela um owner ou admin com e-mail que receba.',
            count($clinics),
        ));

        return self::SUCCESS;
    }
}
