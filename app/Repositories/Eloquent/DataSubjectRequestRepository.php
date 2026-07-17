<?php

declare(strict_types=1);

namespace App\Repositories\Eloquent;

use App\Models\DataSubjectRequest;
use App\Repositories\Contracts\DataSubjectRequestRepositoryInterface;

class DataSubjectRequestRepository implements DataSubjectRequestRepositoryInterface
{
    public function create(array $data): DataSubjectRequest
    {
        return DataSubjectRequest::create($data);
    }

    public function markExecuted(DataSubjectRequest $request, string $executedBy): DataSubjectRequest
    {
        $request->update([
            'status' => DataSubjectRequest::STATUS_COMPLETED,
            'executed_by' => $executedBy,
            'executed_at' => now(),
        ]);

        return $request;
    }
}
