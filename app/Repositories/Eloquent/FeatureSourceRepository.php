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
use Illuminate\Support\Collection;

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
        return Appointment::query()
            ->where('appointments.clinic_id', $clinicId)
            ->where('appointments.status', AppointmentStatus::Completed->value)
            ->where('appointments.starts_at', '<=', $this->cut($featureDate))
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
