<?php

declare(strict_types=1);

namespace App\Repositories\Concerns;

use App\Enums\AppointmentStatus;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder;

/**
 * Recurso desativado que ainda tem compromisso pela frente.
 *
 * Desativar não cancela o que já estava marcado, então a clínica fica com
 * atendimento agendado para uma sala fechada sem ninguém ser avisado.
 *
 * Só conta o que ainda espera acontecer: concluído, cancelado e falta não
 * seguram o alerta, senão o banner insistiria por causa de atendimento que já
 * saiu hoje mais cedo.
 */
trait FindsInactiveWithUpcomingAppointments
{
    /**
     * @template TModel of Model
     *
     * @param  class-string<TModel>  $model
     * @return Collection<int, TModel>
     */
    protected function inactiveWithUpcomingAppointmentsIn(string $model, string $foreignKey, string $clinicId, CarbonInterface $moment): Collection
    {
        $table = (new $model)->getTable();

        return $model::query()
            ->where('clinic_id', $clinicId)
            ->where('is_active', false)
            ->whereExists(fn (Builder $query) => $query
                ->from('appointments')
                ->whereColumn('appointments.'.$foreignKey, $table.'.id')
                ->whereNull('appointments.deleted_at')
                ->where('appointments.starts_at', '>=', $moment)
                ->whereIn('appointments.status', AppointmentStatus::valuesAwaitingExecution()))
            ->orderBy('name')
            ->orderBy('id')
            ->get();
    }
}
