<?php

declare(strict_types=1);

namespace App\Repositories\Eloquent;

use App\Enums\AppointmentStatus;
use App\Enums\DataSubjectRequestType;
use App\Models\Appointment;
use App\Models\User;
use App\Repositories\Contracts\FeatureSourceRepositoryInterface;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\LazyCollection;

class FeatureSourceRepository implements FeatureSourceRepositoryInterface
{
    private const CLIENTS_PAGE = 1000;

    public function eligibleClients(string $clinicId, CarbonImmutable $featureDate): LazyCollection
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
                    ->where('data_subject_requests.type', DataSubjectRequestType::Deletion->value);
            })
            ->lazyById(self::CLIENTS_PAGE, 'users.id', 'id')
            ->map(fn (User $client): object => (object) [
                'id' => $client->id,
                'birth_date' => $client->birth_date?->toDateString(),
                'created_at' => $client->created_at->toDateTimeString(),
            ]);
    }

    public function appointmentAggregates(
        string $clinicId,
        CarbonImmutable $featureDate,
        array $clientIds,
        ?int $windowDays = null,
    ): Collection {
        $completed = AppointmentStatus::Completed->value;

        return Appointment::query()
            ->where('appointments.clinic_id', $clinicId)
            ->whereIn('appointments.client_id', $clientIds)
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

    public function procedureHistory(string $clinicId, CarbonImmutable $featureDate, array $clientIds): Collection
    {
        return $this->completedUpTo($clinicId, $featureDate, $clientIds)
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

    public function procedureTransitions(
        string $clinicId,
        CarbonImmutable $featureDate,
        array $clientIds,
        int $horizonDays,
    ): Collection {
        $procedures = $this->completedProceduresByDay($clinicId, $featureDate, $clientIds);

        return $this->dayTransitions($clinicId, $featureDate, $clientIds, $horizonDays)
            ->joinSub($procedures, 'anchor', function (JoinClause $join): void {
                $join->on('anchor.client_id', '=', 'transition.client_id')
                    ->on('anchor.day', '=', 'transition.day');
            })
            ->joinSub($procedures, 'next', function (JoinClause $join): void {
                $join->on('next.client_id', '=', 'transition.client_id')
                    ->on('next.day', '=', 'transition.next_day');
            })
            ->groupBy('transition.client_id', 'anchor.procedure_id', 'next.procedure_id')
            ->select(['transition.client_id', 'anchor.procedure_id', 'next.procedure_id as next_procedure_id'])
            ->selectRaw('(array_agg(transition.next_day - transition.day order by transition.day desc))[1] as days_to_next')
            ->get()
            ->map(fn (object $row): object => (object) [
                'client_id' => $row->client_id,
                'procedure_id' => $row->procedure_id,
                'next_procedure_id' => $row->next_procedure_id,
                'days_to_next' => (int) $row->days_to_next,
            ]);
    }

    public function nextDayProcedures(
        string $clinicId,
        CarbonImmutable $featureDate,
        array $clientIds,
        int $horizonDays,
    ): Collection {
        return $this->dayTransitions($clinicId, $featureDate, $clientIds, $horizonDays)
            ->joinSub(
                $this->completedProceduresByDay($clinicId, $featureDate, $clientIds),
                'next',
                function (JoinClause $join): void {
                    $join->on('next.client_id', '=', 'transition.client_id')
                        ->on('next.day', '=', 'transition.next_day');
                },
            )
            ->distinct()
            ->select(['transition.client_id', 'next.procedure_id as next_procedure_id'])
            ->get()
            ->map(fn (object $row): object => (object) [
                'client_id' => $row->client_id,
                'next_procedure_id' => $row->next_procedure_id,
            ]);
    }

    public function firstReturnProcedures(
        string $clinicId,
        CarbonImmutable $featureDate,
        array $clientIds,
        int $horizonDays,
    ): Collection {
        $returns = fn (): Builder => Appointment::query()
            ->where('appointments.clinic_id', $clinicId)
            ->whereIn('appointments.client_id', $clientIds)
            ->where('appointments.status', AppointmentStatus::Completed->value)
            ->where('appointments.starts_at', '>', $this->cut($featureDate))
            ->where('appointments.starts_at', '<', $featureDate->addDays($horizonDays + 1)->startOfDay())
            ->whereIn(
                'appointments.client_id',
                $this->completedUpTo($clinicId, $featureDate, $clientIds)->select('appointments.client_id'),
            );

        $firstReturn = $returns()
            ->groupBy('appointments.client_id')
            ->select('appointments.client_id')
            ->selectRaw('min(appointments.starts_at::date) as return_day');

        $outcomes = $returns()
            ->select(['appointments.client_id', 'appointments.procedure_id'])
            ->selectRaw('appointments.starts_at::date as return_day');

        return DB::query()
            ->fromSub($outcomes, 'outcome')
            ->joinSub($firstReturn, 'first_return', function (JoinClause $join): void {
                $join->on('first_return.client_id', '=', 'outcome.client_id')
                    ->on('first_return.return_day', '=', 'outcome.return_day');
            })
            ->distinct()
            ->select(['outcome.client_id', 'outcome.procedure_id'])
            ->orderBy('outcome.client_id')
            ->orderBy('outcome.procedure_id')
            ->get()
            ->map(fn (object $row): object => (object) [
                'client_id' => $row->client_id,
                'procedure_id' => $row->procedure_id,
            ]);
    }

    /**
     * Cada dia de atendimento concluído da cliente ligado ao dia seguinte dela, até o corte, com no
     * máximo `$horizonDays` entre os dois.
     *
     * @param  list<string>  $clientIds
     */
    private function dayTransitions(
        string $clinicId,
        CarbonImmutable $featureDate,
        array $clientIds,
        int $horizonDays,
    ): QueryBuilder {
        $days = $this->completedUpTo($clinicId, $featureDate, $clientIds)
            ->distinct()
            ->select('appointments.client_id')
            ->selectRaw('appointments.starts_at::date as day');

        $sequence = DB::query()
            ->fromSub($days, 'visit')
            ->select(['visit.client_id', 'visit.day'])
            ->selectRaw('lead(visit.day) over (partition by visit.client_id order by visit.day) as next_day');

        return DB::query()
            ->fromSub($sequence, 'transition')
            ->whereNotNull('transition.next_day')
            ->whereRaw('transition.next_day - transition.day <= ?', [$horizonDays]);
    }

    /**
     * @param  list<string>  $clientIds
     */
    private function completedProceduresByDay(string $clinicId, CarbonImmutable $featureDate, array $clientIds): Builder
    {
        return $this->completedUpTo($clinicId, $featureDate, $clientIds)
            ->distinct()
            ->select(['appointments.client_id', 'appointments.procedure_id'])
            ->selectRaw('appointments.starts_at::date as day');
    }

    /**
     * @param  list<string>  $clientIds
     */
    private function completedUpTo(string $clinicId, CarbonImmutable $featureDate, array $clientIds): Builder
    {
        return Appointment::query()
            ->where('appointments.clinic_id', $clinicId)
            ->whereIn('appointments.client_id', $clientIds)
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
