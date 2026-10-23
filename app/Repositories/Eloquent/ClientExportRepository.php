<?php

declare(strict_types=1);

namespace App\Repositories\Eloquent;

use App\Enums\ClientExportStatus;
use App\Models\ClientExport;
use App\Repositories\Contracts\ClientExportRepositoryInterface;
use Carbon\CarbonInterface;
use Illuminate\Support\LazyCollection;

class ClientExportRepository implements ClientExportRepositoryInterface
{
    public function create(array $data): ClientExport
    {
        return ClientExport::query()->create($data);
    }

    public function findInClinic(string $clinicId, string $id): ?ClientExport
    {
        return ClientExport::query()
            ->where('clinic_id', $clinicId)
            ->find($id);
    }

    public function findRequestedBy(string $requesterId, string $id): ?ClientExport
    {
        return ClientExport::query()
            ->where('requested_by', $requesterId)
            ->find($id);
    }

    public function latestRequestedBy(string $requesterId, CarbonInterface $since): ?ClientExport
    {
        return ClientExport::query()
            ->where('requested_by', $requesterId)
            ->where('created_at', '>=', $since)
            ->latest()
            ->first();
    }

    public function dueForExpiry(CarbonInterface $now): LazyCollection
    {
        return ClientExport::query()
            ->withoutGlobalScope('tenant')
            ->whereNot('status', ClientExportStatus::Expired)
            ->where('expires_at', '<=', $now)
            ->lazyById();
    }

    public function update(ClientExport $export, array $data): ClientExport
    {
        $export->update($data);

        return $export;
    }
}
