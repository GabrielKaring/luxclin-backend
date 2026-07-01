<?php

declare(strict_types=1);

namespace App\Repositories\Eloquent;

use App\Models\Appointment;
use App\Models\ClinicalRecord;
use App\Models\ClinicalRecordAddendum;
use App\Models\ClinicalRecordPhoto;
use App\Repositories\Contracts\ClinicalRecordRepositoryInterface;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;

class ClinicalRecordRepository implements ClinicalRecordRepositoryInterface
{
    public function create(array $data): ClinicalRecord
    {
        return ClinicalRecord::create($data);
    }

    public function find(string $id): ClinicalRecord
    {
        return ClinicalRecord::with(['appointment', 'photos'])->findOrFail($id);
    }

    public function addPhoto(array $data): ClinicalRecordPhoto
    {
        return ClinicalRecordPhoto::create($data);
    }

    public function addAddendum(array $data): ClinicalRecordAddendum
    {
        return ClinicalRecordAddendum::create($data);
    }

    public function timeline(string $clientId, int $perPage = 15): LengthAwarePaginator
    {
        return ClinicalRecord::query()
            ->where('client_id', $clientId)
            ->with([
                'photos',
                'professional:id,name',
                'appointment:id,starts_at,procedure_id',
                'appointment.procedure:id,name',
            ])
            ->orderByDesc('created_at')
            ->paginate($perPage);
    }

    public function professionalHasAttended(string $professionalId, string $clientId): bool
    {
        return Appointment::query()
            ->where('professional_id', $professionalId)
            ->where('client_id', $clientId)
            ->exists();
    }
}
