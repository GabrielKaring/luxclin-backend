<?php

declare(strict_types=1);

namespace App\Repositories\Eloquent;

use App\Enums\ClientImportStatus;
use App\Models\ClientImport;
use App\Repositories\Contracts\ClientImportRepositoryInterface;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\LazyCollection;

class ClientImportRepository implements ClientImportRepositoryInterface
{
    public function create(string $id, array $data): ClientImport
    {
        $import = new ClientImport($data);
        $import->forceFill(['id' => $id])->save();

        return $import;
    }

    public function findInClinic(string $clinicId, string $id, bool $lock = false): ?ClientImport
    {
        return ClientImport::query()
            ->where('clinic_id', $clinicId)
            ->when($lock, static fn (Builder $query): Builder => $query->lockForUpdate())
            ->find($id);
    }

    public function findRequestedBy(string $requesterId, string $id): ?ClientImport
    {
        return ClientImport::query()
            ->where('requested_by', $requesterId)
            ->find($id);
    }

    public function latestRequestedBy(string $requesterId, CarbonInterface $now): ?ClientImport
    {
        return ClientImport::query()
            ->where('requested_by', $requesterId)
            ->whereNot('status', ClientImportStatus::Expired)
            ->where('expires_at', '>', $now)
            ->latest()
            ->first();
    }

    public function hasActiveInClinic(string $clinicId): bool
    {
        return ClientImport::query()
            ->where('clinic_id', $clinicId)
            ->whereIn('status', ClientImportStatus::active())
            ->exists();
    }

    public function dueForExpiry(CarbonInterface $now, CarbonInterface $stalledSince): LazyCollection
    {
        return ClientImport::query()
            ->withoutGlobalScope('tenant')
            ->whereNot('status', ClientImportStatus::Expired)
            ->where(static fn (Builder $query): Builder => $query
                ->where('expires_at', '<=', $now)
                ->orWhere(static fn (Builder $stalled): Builder => $stalled
                    ->whereIn('status', ClientImportStatus::active())
                    ->where('updated_at', '<=', $stalledSince)))
            ->lazyById();
    }

    public function update(ClientImport $import, array $data): ClientImport
    {
        $import->update($data);

        return $import;
    }
}
