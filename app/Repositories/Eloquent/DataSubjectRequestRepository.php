<?php

declare(strict_types=1);

namespace App\Repositories\Eloquent;

use App\Enums\DataSubjectRequestStatus;
use App\Enums\DataSubjectRequestType;
use App\Models\DataSubjectRequest;
use App\Repositories\Contracts\DataSubjectRequestRepositoryInterface;
use Illuminate\Database\Eloquent\Collection;

class DataSubjectRequestRepository implements DataSubjectRequestRepositoryInterface
{
    public function create(array $data): DataSubjectRequest
    {
        return DataSubjectRequest::create($data);
    }

    public function listForClient(string $clientId): Collection
    {
        return DataSubjectRequest::query()
            ->with(['executedBy', 'registeredBy'])
            ->where('client_id', $clientId)
            ->latest()
            ->get();
    }

    public function hasPendingOfType(string $clientId, DataSubjectRequestType $type): bool
    {
        return DataSubjectRequest::query()
            ->where('client_id', $clientId)
            ->where('type', $type)
            ->where('status', DataSubjectRequestStatus::Pending)
            ->exists();
    }

    public function clearNotesForClient(string $clientId): void
    {
        DataSubjectRequest::query()
            ->where('client_id', $clientId)
            ->whereNotNull('notes')
            ->get()
            ->each->update(['notes' => null]);
    }

    public function markExecuted(DataSubjectRequest $request, string $executedBy): DataSubjectRequest
    {
        $request->update([
            'status' => DataSubjectRequestStatus::Completed,
            'executed_by' => $executedBy,
            'executed_at' => now(),
        ]);

        return $request;
    }
}
