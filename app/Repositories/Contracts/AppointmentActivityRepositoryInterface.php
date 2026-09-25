<?php

declare(strict_types=1);

namespace App\Repositories\Contracts;

use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Spatie\Activitylog\Models\Activity;

interface AppointmentActivityRepositoryInterface
{
    /**
     * Criações e as edições que mudaram o status para um dos informados ou
     * mudaram o horário, do agendamento ainda ativo da clínica. Cada linha traz
     * appointment_starts_at, client_name e procedure_name do registro atual e
     * o causer carregado com os papéis, mesmo excluído.
     *
     * @param  list<string>  $statusValues
     * @return Collection<int, Activity>
     */
    public function recentForClinic(string $clinicId, CarbonInterface $since, int $limit, array $statusValues): Collection;
}
