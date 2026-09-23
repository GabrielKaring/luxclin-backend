<?php

declare(strict_types=1);

namespace App\Repositories\Contracts;

use App\Models\ClientNote;
use Illuminate\Database\Eloquent\Collection;

interface ClientNoteRepositoryInterface
{
    /**
     * @return Collection<int, ClientNote>
     */
    public function forClient(string $clinicId, string $clientId): Collection;

    public function findForClinic(string $clinicId, string $id): ?ClientNote;

    public function create(array $data): ClientNote;

    public function update(ClientNote $note, array $data): ClientNote;

    public function delete(ClientNote $note): void;
}
