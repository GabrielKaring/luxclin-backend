<?php

declare(strict_types=1);

namespace App\Repositories\Concerns;

use App\Enums\AppointmentStatus;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder;

/**
 * Recurso fora do catálogo que ainda tem compromisso pela frente.
 *
 * Nem desativar nem excluir cancelam o que já estava marcado, então a clínica
 * fica com atendimento agendado para uma sala fechada sem ninguém ser avisado.
 * As duas saídas contam, senão excluir viraria a porta silenciosa que desativar
 * não é.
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
     * @param  string|null  $reservationTable  tabela que liga o agendamento ao recurso, quando a chave não está no próprio agendamento
     * @return Collection<int, TModel>
     */
    protected function inactiveWithUpcomingAppointmentsIn(string $model, string $foreignKey, string $clinicId, CarbonInterface $moment, ?string $reservationTable = null): Collection
    {
        $table = (new $model)->getTable();
        $foreignKeyTable = $reservationTable ?? 'appointments';

        return $model::query()
            ->withTrashed()
            ->where('clinic_id', $clinicId)
            ->where(fn (EloquentBuilder $query) => $query
                ->where($table.'.is_active', false)
                ->orWhereNotNull($table.'.deleted_at'))
            ->whereExists(fn (Builder $query) => $query
                ->from('appointments')
                ->when($reservationTable, fn (Builder $query, string $reservation) => $query
                    ->join($reservation, $reservation.'.appointment_id', '=', 'appointments.id'))
                ->whereColumn($foreignKeyTable.'.'.$foreignKey, $table.'.id')
                ->whereNull('appointments.deleted_at')
                ->where('appointments.starts_at', '>=', $moment)
                ->whereIn('appointments.status', AppointmentStatus::valuesAwaitingExecution()))
            ->orderBy('name')
            ->orderBy('id')
            ->get();
    }
}
