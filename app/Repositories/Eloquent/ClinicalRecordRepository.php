<?php

declare(strict_types=1);

namespace App\Repositories\Eloquent;

use App\Enums\AppointmentStatus;
use App\Models\Appointment;
use App\Models\ClinicalRecord;
use App\Models\ClinicalRecordAddendum;
use App\Models\ClinicalRecordPhoto;
use App\Repositories\Contracts\ClinicalRecordRepositoryInterface;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ClinicalRecordRepository implements ClinicalRecordRepositoryInterface
{
    public function create(array $data): ClinicalRecord
    {
        return ClinicalRecord::create($data);
    }

    public function allForClient(string $clientId): Collection
    {
        return ClinicalRecord::query()
            ->where('client_id', $clientId)
            ->with(['addenda', 'photos'])
            ->orderByDesc('created_at')
            ->get();
    }

    public function photosForClient(string $clientId): Collection
    {
        return ClinicalRecordPhoto::query()
            ->whereIn('clinical_record_id', ClinicalRecord::query()->where('client_id', $clientId)->select('id'))
            ->get();
    }

    public function deletePhotos(Collection $photos): void
    {
        // Deleção por model (não em massa) para disparar o evento auditado
        // pelo LogsActivity de cada ClinicalRecordPhoto.
        foreach ($photos as $photo) {
            $photo->delete();
        }
    }

    public function find(string $id): ClinicalRecord
    {
        return ClinicalRecord::with(['appointment', 'photos'])->findOrFail($id);
    }

    public function update(ClinicalRecord $record, array $data): ClinicalRecord
    {
        $record->update($data);

        return $record;
    }

    public function addPhoto(array $data): ClinicalRecordPhoto
    {
        return ClinicalRecordPhoto::create($data);
    }

    public function addAddendum(array $data): ClinicalRecordAddendum
    {
        return ClinicalRecordAddendum::create($data);
    }

    public function findByAppointment(string $appointmentId): ?ClinicalRecord
    {
        return ClinicalRecord::query()
            ->where('appointment_id', $appointmentId)
            ->first();
    }

    public function timeline(string $clientId, int $perPage = 15, ?string $appointmentId = null): LengthAwarePaginator
    {
        // Ordena pela data exibida (starts_at do atendimento), com desempate
        // por created_at para registros do mesmo atendimento.
        return ClinicalRecord::query()
            ->select('clinical_records.*')
            ->leftJoin('appointments', 'appointments.id', '=', 'clinical_records.appointment_id')
            ->where('clinical_records.client_id', $clientId)
            ->when(
                $appointmentId !== null,
                fn (Builder $query) => $query->where('clinical_records.appointment_id', $appointmentId),
            )
            ->with([
                'photos' => fn (HasMany $query) => $query->orderBy('created_at')->orderBy('id'),
                'addenda' => fn (HasMany $query) => $query->orderBy('created_at')->orderBy('id'),
                'addenda.author:id,name',
                'professional:id,name',
                'appointment:id,starts_at,procedure_id',
                'appointment.procedure:id,name',
            ])
            ->orderByDesc('appointments.starts_at')
            ->orderByDesc('clinical_records.created_at')
            ->paginate($perPage);
    }

    public function findManyForClient(string $clientId, array $ids): Collection
    {
        return ClinicalRecord::query()
            ->where('client_id', $clientId)
            ->whereIn('id', $ids)
            ->with([
                'photos' => fn (HasMany $query) => $query->orderBy('created_at')->orderBy('id'),
                'professional:id,name',
                'appointment:id,starts_at,procedure_id',
                'appointment.procedure:id,name',
            ])
            ->get();
    }

    public function professionalHasAttended(string $professionalId, string $clientId): bool
    {
        // "Atendeu" = teve atendimento efetivo. Agendamentos apenas pendentes,
        // confirmados, cancelados ou no-show não concedem acesso ao histórico.
        return Appointment::query()
            ->where('professional_id', $professionalId)
            ->where('client_id', $clientId)
            ->whereIn('status', [AppointmentStatus::InProgress->value, AppointmentStatus::Completed->value])
            ->exists();
    }
}
