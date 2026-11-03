<?php

declare(strict_types=1);

namespace App\Repositories\Eloquent;

use App\DTOs\Client\ClientListEntry;
use App\DTOs\Client\ClientSummaryData;
use App\Enums\AppointmentStatus;
use App\Models\Appointment;
use App\Models\User;
use App\Repositories\Concerns\QueriesUsersByRoleInClinic;
use App\Repositories\Contracts\ClientRepositoryInterface;
use App\Support\Cpf;
use App\Support\LikePattern;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\LazyCollection;
use Spatie\Permission\PermissionRegistrar;

class ClientRepository implements ClientRepositoryInterface
{
    use QueriesUsersByRoleInClinic;

    /**
     * Restringe a consulta aos usuários da clínica que possuem o papel 'client'.
     */
    private function clientsQuery(string $clinicId)
    {
        return User::query()
            ->where('users.clinic_id', $clinicId)
            ->whereHas('roles', fn ($q) => $q->where('name', 'client'));
    }

    public function paginate(string $clinicId, int $perPage, ?string $search = null, ?bool $active = null, ?string $attendedBy = null): LengthAwarePaginator
    {
        return $this->withCompletedVisits($this->clientsQuery($clinicId), $clinicId)
            ->when($search, function ($q) use ($search): void {
                $digits = Cpf::digits($search);

                $q->where(function ($q) use ($search, $digits): void {
                    $q->where('users.name', 'ilike', LikePattern::contains($search));

                    if ($digits !== '') {
                        $q->orWhereRaw("regexp_replace(users.phone, '\\D', '', 'g') ilike ?", ["%{$digits}%"])
                            ->orWhere('users.cpf', 'ilike', "%{$digits}%");
                    }
                });
            })
            ->when($active !== null, fn ($q) => $q->where('users.is_active', $active))
            ->when($attendedBy !== null, fn ($q) => $q->whereHas(
                'appointmentsAsClient',
                fn ($appointments) => $appointments
                    ->where('professional_id', $attendedBy)
                    ->whereIn('status', AppointmentStatus::valuesAttended()),
            ))
            ->orderBy('users.name')
            ->paginate($perPage)
            ->through(fn (User $client): ClientListEntry => $this->listEntry($client));
    }

    // Sem usuário autenticado (fila), a relação roles() do Spatie filtraria pelo team ambiente: o papel é lido no pivô.
    public function exportEntries(string $clinicId): LazyCollection
    {
        return $this->withCompletedVisits($this->withRoleInClinic($clinicId, ['client']), $clinicId)
            ->whereNull('users.anonymized_at')
            ->orderBy('users.name')
            ->orderBy('users.id')
            ->lazy()
            ->map(fn (User $client): ClientListEntry => $this->listEntry($client));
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
        activity()->withoutLogs(fn () => $client->update([
            'name' => 'Titular anonimizado',
            'email' => "anon-{$client->id}@anonimizado.invalid",
            'pending_email' => null,
            'cpf' => null,
            'phone' => null,
            'birth_date' => null,
            'gender' => null,
            'notes' => null,
            'guardian_name' => null,
            'guardian_cpf' => null,
            'is_active' => false,
            'anonymized_at' => now(),
        ]));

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

    public function cpfsTakenInClinic(string $clinicId, array $cpfs): array
    {
        if ($cpfs === []) {
            return [];
        }

        return User::query()
            ->withTrashed()
            ->where('clinic_id', $clinicId)
            ->whereIn('cpf', $cpfs)
            ->distinct()
            ->pluck('cpf')
            ->all();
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

        $row = $this->selectCompletedVisits($client->appointmentsAsClient()->toBase())
            ->selectRaw('sum(price) filter (where status = ?) as total_investment', [$completed])
            ->selectRaw(
                "min(starts_at) filter (where status in ({$openPlaceholders}) and starts_at > ?) as next_appointment",
                [...$open, $now],
            )
            ->first();

        return new ClientSummaryData(
            completedSessions: (int) $row->completed_sessions,
            firstVisit: $this->utcOrNull($row->first_visit),
            lastVisit: $this->utcOrNull($row->last_visit),
            nextAppointment: $this->utcOrNull($row->next_appointment),
            totalInvestment: round((float) $row->total_investment, 2),
        );
    }

    /**
     * @param  Builder<User>  $clients
     * @return Builder<User>
     */
    private function withCompletedVisits(Builder $clients, string $clinicId): Builder
    {
        $visits = $this->selectCompletedVisits(
            Appointment::query()
                ->toBase()
                ->where('appointments.clinic_id', $clinicId)
                ->groupBy('appointments.client_id')
                ->select('appointments.client_id'),
        );

        return $clients
            ->leftJoinSub($visits, 'visits', 'visits.client_id', '=', 'users.id')
            ->select('users.*', 'visits.completed_sessions', 'visits.first_visit', 'visits.last_visit');
    }

    private function listEntry(User $client): ClientListEntry
    {
        return new ClientListEntry(
            client: $client,
            completedSessions: (int) $client->getAttribute('completed_sessions'),
            firstVisit: $this->utcOrNull($client->getAttribute('first_visit')),
            lastVisit: $this->utcOrNull($client->getAttribute('last_visit')),
        );
    }

    private function selectCompletedVisits(QueryBuilder $appointments): QueryBuilder
    {
        $completed = AppointmentStatus::Completed->value;

        return $appointments
            ->selectRaw('count(*) filter (where status = ?) as completed_sessions', [$completed])
            ->selectRaw('min(starts_at) filter (where status = ?) as first_visit', [$completed])
            ->selectRaw('max(starts_at) filter (where status = ?) as last_visit', [$completed]);
    }

    private function utcOrNull(?string $timestamp): ?CarbonImmutable
    {
        return $timestamp !== null ? CarbonImmutable::parse($timestamp, 'UTC') : null;
    }
}
