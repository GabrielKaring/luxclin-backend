<?php

declare(strict_types=1);

namespace App\Repositories\Contracts;

use App\Models\ClientAlert;
use Illuminate\Database\Eloquent\Collection;

interface ClientAlertRepositoryInterface
{
    /**
     * @return Collection<int, ClientAlert>
     */
    public function forClient(string $clinicId, string $clientId): Collection;

    public function findForClinic(string $clinicId, string $id): ?ClientAlert;

    public function create(array $data): ClientAlert;

    public function update(ClientAlert $alert, array $data): ClientAlert;

    public function delete(ClientAlert $alert): void;
}
