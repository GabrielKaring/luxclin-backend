<?php

declare(strict_types=1);

namespace App\Repositories\Contracts;

use App\Models\ClientDocument;
use Illuminate\Database\Eloquent\Collection;

interface ClientDocumentRepositoryInterface
{
    /**
     * @return Collection<int, ClientDocument>
     */
    public function forClient(string $clinicId, string $clientId): Collection;

    public function findForClinic(string $clinicId, string $id): ?ClientDocument;

    public function create(array $data): ClientDocument;

    public function delete(ClientDocument $document): void;

    /**
     * @param  Collection<int, ClientDocument>  $documents
     */
    public function deleteMany(Collection $documents): void;
}
