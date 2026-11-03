<?php

declare(strict_types=1);

namespace App\Repositories\Contracts;

use App\DTOs\Client\ClientListEntry;
use App\DTOs\Client\ClientSummaryData;
use App\Enums\AppointmentStatus;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\LazyCollection;

interface ClientRepositoryInterface
{
    /** @return LengthAwarePaginator<int, ClientListEntry> */
    public function paginate(string $clinicId, int $perPage, ?string $search = null, ?bool $active = null, ?string $attendedBy = null): LengthAwarePaginator;

    /**
     * Todos os pacientes da clínica, ativos e inativos, em ordem alfabética, sem os anonimizados.
     *
     * @return LazyCollection<int, ClientListEntry>
     */
    public function exportEntries(string $clinicId): LazyCollection;

    public function create(array $data): User;

    public function update(User $client, array $data): User;

    public function deactivate(User $client): User;

    public function anonymize(User $client): User;

    public function cpfExistsInClinic(string $cpf, string $clinicId, ?string $exceptId = null): bool;

    /**
     * @param  list<string>  $cpfs
     * @return list<string>
     */
    public function cpfsTakenInClinic(string $clinicId, array $cpfs): array;

    public function paginateAppointments(User $client, ?AppointmentStatus $status = null): LengthAwarePaginator;

    public function summarizeAppointments(User $client, CarbonInterface $now): ClientSummaryData;
}
