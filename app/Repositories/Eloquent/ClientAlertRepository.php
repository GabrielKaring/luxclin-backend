<?php

declare(strict_types=1);

namespace App\Repositories\Eloquent;

use App\Enums\ClientAlertType;
use App\Models\ClientAlert;
use App\Repositories\Contracts\ClientAlertRepositoryInterface;
use Illuminate\Database\Eloquent\Collection;

class ClientAlertRepository implements ClientAlertRepositoryInterface
{
    public function forClient(string $clinicId, string $clientId): Collection
    {
        return ClientAlert::query()
            ->where('clinic_id', $clinicId)
            ->where('client_id', $clientId)
            ->orderByRaw('CASE WHEN type = ? THEN 0 ELSE 1 END', [ClientAlertType::Allergy->value])
            ->orderBy('created_at')
            ->get();
    }

    public function findForClinic(string $clinicId, string $id): ?ClientAlert
    {
        return ClientAlert::query()
            ->where('clinic_id', $clinicId)
            ->whereKey($id)
            ->first();
    }

    public function create(array $data): ClientAlert
    {
        return ClientAlert::create($data)->fresh();
    }

    public function update(ClientAlert $alert, array $data): ClientAlert
    {
        $alert->update($data);

        return $alert->fresh();
    }

    public function delete(ClientAlert $alert): void
    {
        $alert->delete();
    }
}
