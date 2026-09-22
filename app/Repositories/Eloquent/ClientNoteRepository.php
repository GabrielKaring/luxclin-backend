<?php

declare(strict_types=1);

namespace App\Repositories\Eloquent;

use App\Models\ClientNote;
use App\Repositories\Contracts\ClientNoteRepositoryInterface;
use Illuminate\Database\Eloquent\Collection;

class ClientNoteRepository implements ClientNoteRepositoryInterface
{
    public function forClient(string $clinicId, string $clientId): Collection
    {
        return ClientNote::query()
            ->with('author')
            ->where('clinic_id', $clinicId)
            ->where('client_id', $clientId)
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->get();
    }

    public function findForClinic(string $clinicId, string $id): ?ClientNote
    {
        return ClientNote::query()
            ->where('clinic_id', $clinicId)
            ->whereKey($id)
            ->first();
    }

    public function create(array $data): ClientNote
    {
        return ClientNote::create($data)->fresh('author');
    }

    public function update(ClientNote $note, array $data): ClientNote
    {
        $note->update($data);

        return $note->fresh('author');
    }

    public function delete(ClientNote $note): void
    {
        $note->delete();
    }
}
