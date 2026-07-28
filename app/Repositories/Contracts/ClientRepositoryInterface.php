<?php

declare(strict_types=1);

namespace App\Repositories\Contracts;

use App\Enums\AppointmentStatus;
use App\Models\User;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;

interface ClientRepositoryInterface
{
    public function paginate(string $clinicId, ?string $search = null, ?bool $active = null): LengthAwarePaginator;

    public function create(array $data): User;

    public function update(User $client, array $data): User;

    public function deactivate(User $client): User;

    public function anonymize(User $client): User;

    public function cpfExistsInClinic(string $cpf, string $clinicId, ?string $exceptId = null): bool;

    public function paginateAppointments(User $client, ?AppointmentStatus $status = null): LengthAwarePaginator;
}
