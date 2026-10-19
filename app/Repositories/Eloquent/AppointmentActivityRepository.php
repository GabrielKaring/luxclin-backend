<?php

declare(strict_types=1);

namespace App\Repositories\Eloquent;

use App\Enums\ActivityLogEvent;
use App\Models\Appointment;
use App\Models\User;
use App\Repositories\Contracts\AppointmentActivityRepositoryInterface;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Database\Eloquent\SoftDeletingScope;
use Illuminate\Support\Collection;
use Spatie\Activitylog\Models\Activity;

class AppointmentActivityRepository implements AppointmentActivityRepositoryInterface
{
    public function recentForClinic(string $clinicId, CarbonInterface $since, int $limit, array $statusValues): Collection
    {
        $log = (new Activity)->getTable();

        // O activity_log não tem clinic_id nem passa pelo escopo de tenant: o
        // isolamento entre clínicas vem só do join com appointments.clinic_id.
        return Activity::query()
            ->select("{$log}.*")
            ->addSelect([
                'appointments.starts_at as appointment_starts_at',
                'clients.name as client_name',
                'procedures.name as procedure_name',
            ])
            ->join('appointments', 'appointments.id', '=', "{$log}.subject_id")
            ->leftJoin('users as clients', 'clients.id', '=', 'appointments.client_id')
            ->leftJoin('procedures', 'procedures.id', '=', 'appointments.procedure_id')
            ->where("{$log}.subject_type", (new Appointment)->getMorphClass())
            ->where('appointments.clinic_id', $clinicId)
            ->whereNull('appointments.deleted_at')
            ->where("{$log}.created_at", '>=', $since)
            ->where(fn (Builder $query): Builder => $query
                ->where("{$log}.event", ActivityLogEvent::Created->value)
                ->orWhere(fn (Builder $updated): Builder => $updated
                    ->where("{$log}.event", ActivityLogEvent::Updated->value)
                    ->where(fn (Builder $changed): Builder => $changed
                        ->whereIn("{$log}.properties->attributes->status", $statusValues)
                        ->orWhere(fn (Builder $moved): Builder => $moved
                            ->whereNotNull("{$log}.properties->attributes->starts_at")
                            ->where(fn (Builder $status): Builder => $status
                                ->whereNull("{$log}.properties->attributes->status")
                                ->orWhereNotIn("{$log}.properties->attributes->status", $statusValues))))))
            ->with(['causer' => fn (MorphTo $causer): MorphTo => $causer
                ->withoutGlobalScope(SoftDeletingScope::class)
                ->morphWith([User::class => ['roles']])])
            ->withCasts(['appointment_starts_at' => 'datetime'])
            ->orderByDesc("{$log}.created_at")
            ->orderByDesc("{$log}.id")
            ->limit($limit)
            ->get();
    }
}
