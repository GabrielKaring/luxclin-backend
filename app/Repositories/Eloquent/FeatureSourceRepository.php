<?php

declare(strict_types=1);

namespace App\Repositories\Eloquent;

use App\Enums\AppointmentStatus;
use App\Models\Appointment;
use App\Models\DataSubjectRequest;
use App\Models\User;
use App\Repositories\Contracts\FeatureSourceRepositoryInterface;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class FeatureSourceRepository implements FeatureSourceRepositoryInterface
{
    public function eligibleClients(string $clinicId, CarbonImmutable $featureDate): Collection
    {
        return $this->clientsOf($clinicId)
            ->select(['users.id', 'users.birth_date', 'users.created_at'])
            ->whereNull('users.anonymized_at')
            ->where('users.created_at', '<=', $this->cut($featureDate))
            ->whereNotExists(function ($query) use ($clinicId): void {
                $query->selectRaw('1')
                    ->from('data_subject_requests')
                    ->whereColumn('data_subject_requests.client_id', 'users.id')
                    ->where('data_subject_requests.clinic_id', $clinicId)
                    ->where('data_subject_requests.type', DataSubjectRequest::TYPE_DELETION);
            })
            ->get()
            ->map(fn (User $client): object => (object) [
                'id' => $client->id,
                'birth_date' => $client->birth_date?->toDateString(),
                'created_at' => $client->created_at->toDateTimeString(),
            ]);
    }

    public function appointmentAggregates(
        string $clinicId,
        CarbonImmutable $featureDate,
        ?int $windowDays = null,
    ): Collection {
        $completed = AppointmentStatus::Completed->value;

        return Appointment::query()
            ->where('appointments.clinic_id', $clinicId)
            ->where('appointments.starts_at', '<=', $this->cut($featureDate))
            ->when(
                $windowDays !== null,
                fn (Builder $query): Builder => $query->where(
                    'appointments.starts_at',
                    '>=',
                    $featureDate->subDays($windowDays - 1)->startOfDay(),
                ),
            )
            ->groupBy('appointments.client_id')
            ->selectRaw('appointments.client_id')
            ->selectRaw('count(*) as appointments_count')
            ->selectRaw('count(*) filter (where appointments.status = ?) as completed_count', [$completed])
            ->selectRaw('sum(appointments.price) filter (where appointments.status = ?) as completed_revenue', [$completed])
            ->selectRaw(
                'count(distinct appointments.procedure_id) filter (where appointments.status = ?) as distinct_procedures',
                [$completed],
            )
            ->selectRaw('min(appointments.starts_at) as first_starts_at')
            ->selectRaw('max(appointments.starts_at) as last_starts_at')
            ->get()
            ->keyBy('client_id')
            ->map(fn ($row): object => (object) [
                'appointments_count' => (int) $row->appointments_count,
                'completed_count' => (int) $row->completed_count,
                'completed_revenue' => $row->completed_revenue,
                'distinct_procedures' => (int) $row->distinct_procedures,
                'first_starts_at' => $row->first_starts_at,
                'last_starts_at' => $row->last_starts_at,
            ]);
    }

    public function procedureHistory(string $clinicId, CarbonImmutable $featureDate): Collection
    {
        return $this->completedUpTo($clinicId, $featureDate)
            ->groupBy('appointments.client_id', 'appointments.procedure_id')
            ->selectRaw('appointments.client_id')
            ->selectRaw('appointments.procedure_id')
            ->selectRaw('count(*) as times_done')
            ->selectRaw('max(appointments.starts_at) as last_done_at')
            ->get()
            ->map(fn ($row): object => (object) [
                'client_id' => $row->client_id,
                'procedure_id' => $row->procedure_id,
                'times_done' => (int) $row->times_done,
                'last_done_at' => $row->last_done_at,
            ]);
    }

    /**
     * Por paciente e procedimento X, a primeira ocorrência concluída de X e, para cada Y, a primeira
     * ocorrência concluída de Y posterior a ela dentro do horizonte, em dias de calendário. Quem fez
     * X sem nada depois vem numa linha só, com Y e os dias nulos, porque ainda conta na coorte.
     */
    public function procedureTransitions(string $clinicId, CarbonImmutable $featureDate, int $horizonDays): Collection
    {
        $anchors = $this->completedUpTo($clinicId, $featureDate)
            ->groupBy('appointments.client_id', 'appointments.procedure_id')
            ->select(['appointments.client_id', 'appointments.procedure_id'])
            ->selectRaw('min(appointments.starts_at) as first_done_at');

        return $this->nextProceduresAfter($anchors, $clinicId, $featureDate, $horizonDays)
            ->addSelect('anchor.procedure_id')
            ->selectRaw('min(next.starts_at::date - anchor.first_done_at::date) as days_to_next')
            ->groupBy('anchor.procedure_id')
            ->get()
            ->map(fn (object $row): object => (object) [
                'client_id' => $row->client_id,
                'procedure_id' => $row->procedure_id,
                'first_done_at' => $row->first_done_at,
                'next_procedure_id' => $row->next_procedure_id,
                'days_to_next' => $row->days_to_next === null ? null : (int) $row->days_to_next,
            ]);
    }

    /**
     * A mesma leitura da coorte, ancorada no primeiro atendimento concluído da paciente em vez da
     * primeira ocorrência de X: é a base do lift, com a mesma janela para não enviesá-lo. Y feito no
     * próprio primeiro atendimento não conta, como a própria ocorrência de X não conta na coorte.
     */
    public function firstAppointmentTransitions(
        string $clinicId,
        CarbonImmutable $featureDate,
        int $horizonDays,
    ): Collection {
        $anchors = $this->completedUpTo($clinicId, $featureDate)
            ->groupBy('appointments.client_id')
            ->select('appointments.client_id')
            ->selectRaw('min(appointments.starts_at) as first_done_at');

        return $this->nextProceduresAfter($anchors, $clinicId, $featureDate, $horizonDays)
            ->get()
            ->map(fn (object $row): object => (object) [
                'client_id' => $row->client_id,
                'first_done_at' => $row->first_done_at,
                'next_procedure_id' => $row->next_procedure_id,
            ]);
    }

    private function nextProceduresAfter(
        Builder $anchors,
        string $clinicId,
        CarbonImmutable $featureDate,
        int $horizonDays,
    ): QueryBuilder {
        $completed = $this->completedUpTo($clinicId, $featureDate)
            ->select(['appointments.client_id', 'appointments.procedure_id', 'appointments.starts_at']);

        return DB::query()
            ->fromSub($anchors, 'anchor')
            ->leftJoinSub($completed, 'next', function (JoinClause $join) use ($horizonDays): void {
                $join->on('next.client_id', '=', 'anchor.client_id')
                    ->on('next.starts_at', '>', 'anchor.first_done_at')
                    ->whereRaw('next.starts_at::date - anchor.first_done_at::date <= ?', [$horizonDays]);
            })
            ->groupBy('anchor.client_id', 'anchor.first_done_at', 'next.procedure_id')
            ->select(['anchor.client_id', 'anchor.first_done_at', 'next.procedure_id as next_procedure_id']);
    }

    private function completedUpTo(string $clinicId, CarbonImmutable $featureDate): Builder
    {
        return Appointment::query()
            ->where('appointments.clinic_id', $clinicId)
            ->where('appointments.status', AppointmentStatus::Completed->value)
            ->where('appointments.starts_at', '<=', $this->cut($featureDate));
    }

    private function clientsOf(string $clinicId): Builder
    {
        $pivotTable = config('permission.table_names.model_has_roles');
        $rolesTable = config('permission.table_names.roles');
        $morphKey = config('permission.column_names.model_morph_key');
        $teamKey = config('permission.column_names.team_foreign_key');
        $roleKey = config('permission.column_names.role_pivot_key') ?? 'role_id';

        return User::query()
            ->join($pivotTable, function ($join) use ($pivotTable, $morphKey): void {
                $join->on("{$pivotTable}.{$morphKey}", '=', 'users.id')
                    ->where("{$pivotTable}.model_type", '=', (new User)->getMorphClass());
            })
            ->join($rolesTable, "{$rolesTable}.id", '=', "{$pivotTable}.{$roleKey}")
            ->where('users.clinic_id', $clinicId)
            ->where("{$pivotTable}.{$teamKey}", $clinicId)
            ->where("{$rolesTable}.guard_name", 'api')
            ->where("{$rolesTable}.name", 'client');
    }

    private function cut(CarbonImmutable $featureDate): CarbonImmutable
    {
        return $featureDate->endOfDay();
    }
}
