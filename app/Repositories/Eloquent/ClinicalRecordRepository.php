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
use Illuminate\Support\Facades\DB;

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
            ->whereIn('clinical_record_id', ClinicalRecord::ofClientWithTrashed($clientId)->select('id'))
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

    public function findForUpdate(string $id): ClinicalRecord
    {
        return ClinicalRecord::query()->lockForUpdate()->findOrFail($id);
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
        return $this->sessionsOf($clientId)
            ->when(
                $appointmentId !== null,
                fn (Builder $query) => $query->where('clinical_records.appointment_id', $appointmentId),
            )
            ->with(['photos' => fn (HasMany $query) => $query->orderBy('created_at')->orderBy('id')])
            ->paginate($perPage);
    }

    public function historyForClient(string $clientId): Collection
    {
        return $this->sessionsOf($clientId)->get();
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

    public function appliedProductVocabulary(int $limit): array
    {
        $trimmedName = 'btrim(product.value, E\' \t\n\r\')';

        $variants = ClinicalRecord::query()
            ->whereRaw("json_typeof(clinical_records.applied_products) = 'array'")
            ->toBase()
            ->crossJoin(DB::raw('json_array_elements_text(clinical_records.applied_products) AS product(value)'))
            ->whereRaw($trimmedName." <> ''")
            ->selectRaw("lower({$trimmedName}) AS normalized_name, {$trimmedName} AS name, COUNT(*) AS uses")
            ->groupByRaw("lower({$trimmedName}), {$trimmedName}");

        $mostUsedSpelling = '(array_agg(name ORDER BY uses DESC, name ASC))[1]';

        return DB::query()
            ->fromSub($variants, 'variants')
            ->selectRaw($mostUsedSpelling.' AS name, SUM(uses) AS uses')
            ->groupBy('normalized_name')
            ->orderByRaw('SUM(uses) DESC')
            ->orderByRaw($mostUsedSpelling.' ASC')
            ->limit($limit)
            ->get()
            ->map(fn (object $row): array => [
                'name' => (string) $row->name,
                'uses' => (int) $row->uses,
            ])
            ->all();
    }

    public function professionalHasAttended(string $professionalId, string $clientId): bool
    {
        return Appointment::query()
            ->where('professional_id', $professionalId)
            ->where('client_id', $clientId)
            ->whereIn('status', AppointmentStatus::valuesAttended())
            ->exists();
    }

    /**
     * Ordena pela data exibida (starts_at do atendimento), com desempate
     * por created_at para registros do mesmo atendimento.
     */
    private function sessionsOf(string $clientId): Builder
    {
        return ClinicalRecord::query()
            ->select('clinical_records.*')
            ->leftJoin('appointments', 'appointments.id', '=', 'clinical_records.appointment_id')
            ->where('clinical_records.client_id', $clientId)
            ->with([
                'addenda' => fn (HasMany $query) => $query->orderBy('created_at')->orderBy('id'),
                'addenda.author:id,name',
                'professional:id,name',
                'appointment:id,starts_at,procedure_id',
                'appointment.procedure:id,name',
            ])
            ->orderByDesc('appointments.starts_at')
            ->orderByDesc('clinical_records.created_at');
    }
}
