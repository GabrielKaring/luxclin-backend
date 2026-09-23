<?php

declare(strict_types=1);

namespace App\Repositories\Eloquent;

use App\Models\ClientDocument;
use App\Repositories\Contracts\ClientDocumentRepositoryInterface;
use Illuminate\Database\Eloquent\Collection;

class ClientDocumentRepository implements ClientDocumentRepositoryInterface
{
    public function forClient(string $clinicId, string $clientId): Collection
    {
        return ClientDocument::query()
            ->with('uploader')
            ->where('clinic_id', $clinicId)
            ->where('client_id', $clientId)
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->get();
    }

    public function findForClinic(string $clinicId, string $id): ?ClientDocument
    {
        return ClientDocument::query()
            ->where('clinic_id', $clinicId)
            ->whereKey($id)
            ->first();
    }

    public function create(array $data): ClientDocument
    {
        return ClientDocument::create($data)->fresh('uploader');
    }

    public function delete(ClientDocument $document): void
    {
        $document->delete();
    }

    public function deleteMany(Collection $documents): void
    {
        foreach ($documents as $document) {
            $document->delete();
        }
    }
}
