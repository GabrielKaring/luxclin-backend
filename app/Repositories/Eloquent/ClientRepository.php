<?php

declare(strict_types=1);

namespace App\Repositories\Eloquent;

use App\DTOs\Client\ClientSummaryData;
use App\Enums\AppointmentStatus;
use App\Models\User;
use App\Repositories\Contracts\ClientRepositoryInterface;
use App\Support\Cpf;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Spatie\Permission\PermissionRegistrar;

class ClientRepository implements ClientRepositoryInterface
{
    /**
     * Restringe a consulta aos usuários da clínica que possuem o papel 'client'.
     */
    private function clientsQuery(string $clinicId)
    {
        return User::query()
            ->where('users.clinic_id', $clinicId)
            ->whereHas('roles', fn ($q) => $q->where('name', 'client'));
    }

    public function paginate(string $clinicId, ?string $search = null, ?bool $active = null): LengthAwarePaginator
    {
        return $this->clientsQuery($clinicId)
            ->when($search, function ($q) use ($search): void {
                $digits = Cpf::digits($search);

                $q->where(function ($q) use ($search, $digits): void {
                    $q->where('name', 'ilike', "%{$search}%");

                    // Telefone e CPF são armazenados com formatação livre; a busca compara
                    // apenas dígitos (via regexp_replace) para casar independente da máscara.
                    if ($digits !== '') {
                        $q->orWhereRaw("regexp_replace(users.phone, '\\D', '', 'g') ilike ?", ["%{$digits}%"])
                            ->orWhere('cpf', 'ilike', "%{$digits}%");
                    }
                });
            })
            ->when($active !== null, fn ($q) => $q->where('is_active', $active))
            ->orderBy('name')
            ->paginate(15);
    }

    public function create(array $data): User
    {
        $client = User::create($data);

        app(PermissionRegistrar::class)->setPermissionsTeamId($client->clinic_id);
        $client->assignRole('client');

        return $client;
    }

    public function update(User $client, array $data): User
    {
        $client->update($data);

        return $client->fresh();
    }

    public function deactivate(User $client): User
    {
        $client->update(['is_active' => false]);

        return $client->fresh();
    }

    public function anonymize(User $client): User
    {
        $client->update([
            'name' => 'Titular anonimizado',
            'email' => "anon-{$client->id}@anonimizado.invalid",
            'cpf' => null,
            'phone' => null,
            'birth_date' => null,
            'gender' => null,
            'notes' => null,
            'guardian_name' => null,
            'guardian_cpf' => null,
            'is_active' => false,
            'anonymized_at' => now(),
        ]);

        return $client->fresh();
    }

    public function cpfExistsInClinic(string $cpf, string $clinicId, ?string $exceptId = null): bool
    {
        return User::query()
            ->withTrashed()
            ->where('clinic_id', $clinicId)
            ->where('cpf', $cpf)
            ->when($exceptId, fn ($q) => $q->where('id', '!=', $exceptId))
            ->exists();
    }

    public function paginateAppointments(User $client, ?AppointmentStatus $status = null): LengthAwarePaginator
    {
        return $client->appointmentsAsClient()
            ->with(['procedure', 'professional'])
            ->when($status !== null, fn ($query) => $query->where('status', $status->value))
            ->orderByDesc('starts_at')
            ->paginate(15);
    }

    public function summarizeAppointments(User $client, CarbonInterface $now): ClientSummaryData
    {
        $completed = AppointmentStatus::Completed->value;
        $open = AppointmentStatus::valuesStillOpen();
        $openPlaceholders = implode(', ', array_fill(0, count($open), '?'));

        $row = $client->appointmentsAsClient()
            ->toBase()
            ->selectRaw('count(*) filter (where status = ?) as completed_sessions', [$completed])
            ->selectRaw('min(starts_at) filter (where status = ?) as first_visit', [$completed])
            ->selectRaw('max(starts_at) filter (where status = ?) as last_visit', [$completed])
            ->selectRaw('sum(price) filter (where status = ?) as total_investment', [$completed])
            ->selectRaw(
                "min(starts_at) filter (where status in ({$openPlaceholders}) and starts_at > ?) as next_appointment",
                [...$open, $now],
            )
            ->first();

        return new ClientSummaryData(
            completedSessions: (int) $row->completed_sessions,
            firstVisit: $row->first_visit !== null ? CarbonImmutable::parse($row->first_visit, 'UTC') : null,
            lastVisit: $row->last_visit !== null ? CarbonImmutable::parse($row->last_visit, 'UTC') : null,
            nextAppointment: $row->next_appointment !== null ? CarbonImmutable::parse($row->next_appointment, 'UTC') : null,
            totalInvestment: round((float) $row->total_investment, 2),
        );
    }
}
