<?php

declare(strict_types=1);

namespace App\Services\Client;

use App\DTOs\Client\ClientListEntry;
use App\DTOs\Client\ClientListItem;
use App\DTOs\Client\ClientSummaryData;
use App\Enums\AppointmentStatus;
use App\Enums\Gender;
use App\Enums\PermissionName;
use App\Exceptions\ResourceConflictException;
use App\Models\User;
use App\Repositories\Contracts\AppointmentRepositoryInterface;
use App\Repositories\Contracts\ClientRepositoryInterface;
use App\Repositories\Contracts\ClinicalRecordRepositoryInterface;
use App\Repositories\Contracts\DataSubjectRequestRepositoryInterface;
use App\Repositories\Contracts\TokenRepositoryInterface;
use App\Services\Clinic\ClinicProfile;
use App\Services\User\AccountDeletion;
use App\Support\Cpf;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

class ClientService
{
    private const NEW_CLIENT_WINDOW_DAYS = 30;

    public function __construct(
        private readonly ClientRepositoryInterface $clients,
        private readonly ClinicalRecordRepositoryInterface $records,
        private readonly ClinicProfile $clinic,
        private readonly AppointmentRepositoryInterface $appointments,
        private readonly AccountDeletion $accountDeletion,
        private readonly DataSubjectRequestRepositoryInterface $dataSubjectRequests,
        private readonly TokenRepositoryInterface $tokens,
    ) {}

    /** @return LengthAwarePaginator<int, ClientListItem> */
    public function list(User $actor, int $perPage, ?string $search = null, ?bool $active = null): LengthAwarePaginator
    {
        $newSince = CarbonImmutable::now($this->clinic->timezoneOf($actor->clinic_id))
            ->startOfDay()
            ->subDays(self::NEW_CLIENT_WINDOW_DAYS);

        $attendedBy = $this->readsWholeClinic($actor) ? null : $actor->id;

        return $this->clients->paginate($actor->clinic_id, $perPage, $search, $active, $attendedBy, exactCpf: ! $actor->seesFullPatientIdentity())
            ->through(fn (ClientListEntry $entry): ClientListItem => new ClientListItem(
                entry: $entry,
                isNew: $this->isNewSince($entry, $newSince),
            ));
    }

    public function create(User $actor, array $data): User
    {
        $this->ensureGuardianForMinor($data);

        $cpf = Cpf::digits($data['cpf']);

        if ($this->clients->cpfExistsInClinic($cpf, $actor->clinic_id)) {
            throw new ResourceConflictException('Já existe um cliente com este CPF nesta clínica.');
        }

        return $this->clients->create($this->mapAttributes($data, $cpf, [
            'clinic_id' => $actor->clinic_id,
            'is_active' => true,
            'is_vip' => $data['is_vip'] ?? false,
        ]));
    }

    public function update(User $actor, User $client, array $data): User
    {
        $this->ensureClientOfClinic($actor, $client);
        $this->ensureGuardianForMinor($data);

        $cpf = Cpf::digits($data['cpf']);

        if ($this->clients->cpfExistsInClinic($cpf, $actor->clinic_id, $client->id)) {
            throw new ResourceConflictException('Já existe um cliente com este CPF nesta clínica.');
        }

        $extra = array_key_exists('is_vip', $data) ? ['is_vip' => $data['is_vip']] : [];

        return $this->clients->update($client, $this->mapAttributes($data, $cpf, $extra));
    }

    public function find(User $actor, User $client): User
    {
        $this->ensureClientOfClinic($actor, $client);
        $this->ensureCanReadClient($actor, $client);

        return $client;
    }

    public function deactivate(User $actor, User $client): User
    {
        $this->ensureClientOfClinic($actor, $client);

        return DB::transaction(function () use ($client): User {
            $deactivated = $this->clients->deactivate($client);

            $this->tokens->revokeAllSessions($client->id);

            return $deactivated;
        });
    }

    public function deleteAccount(User $actor, User $client): void
    {
        $this->ensureClientOfClinic($actor, $client);

        if ($client->is_active) {
            throw new ResourceConflictException('Inative o paciente antes de excluí-lo.');
        }

        if ($this->appointments->hasOpenForClientStartingAfter($client->clinic_id, $client->id, now())) {
            throw new ResourceConflictException('O paciente tem agendamento futuro; cancele antes de excluir.');
        }

        if ($this->dataSubjectRequests->hasPendingForClient($client->id)) {
            throw new ResourceConflictException('O paciente tem solicitação LGPD pendente; atenda antes de excluir.');
        }

        $this->accountDeletion->delete($client);
    }

    public function appointments(User $actor, User $client, ?AppointmentStatus $status = null): LengthAwarePaginator
    {
        $this->ensureClientOfClinic($actor, $client);
        $this->ensureCanReadClient($actor, $client);

        return $this->clients->paginateAppointments($client, $status);
    }

    public function summary(User $actor, User $client): ClientSummaryData
    {
        $this->ensureClientOfClinic($actor, $client);
        $this->ensureCanReadClient($actor, $client);

        $summary = $this->clients->summarizeAppointments($client, CarbonImmutable::now('UTC'));

        return $actor->seesAppointmentPrice() ? $summary : $summary->withoutTotalInvestment();
    }

    private function isNewSince(ClientListEntry $entry, CarbonInterface $since): bool
    {
        return ($entry->firstVisit ?? $entry->client->created_at)?->greaterThanOrEqualTo($since) ?? false;
    }

    /**
     * RN02 – Menores de 18 anos exigem nome e CPF do responsável.
     */
    private function ensureGuardianForMinor(array $data): void
    {
        $age = Carbon::parse($data['birth_date'])->age;

        if ($age >= 18) {
            return;
        }

        $errors = [];

        if (empty($data['guardian_name'])) {
            $errors['guardian_name'] = ['O nome do responsável é obrigatório para menores de 18 anos.'];
        }

        if (empty($data['guardian_cpf'])) {
            $errors['guardian_cpf'] = ['O CPF do responsável é obrigatório para menores de 18 anos.'];
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }

    /**
     * Garante que o usuário-alvo pertence à clínica do ator e é um cliente.
     * Caso contrário, comporta-se como recurso inexistente (404).
     */
    private function ensureClientOfClinic(User $actor, User $client): void
    {
        if ($client->clinic_id !== $actor->clinic_id || ! $client->hasRole('client')) {
            throw new NotFoundHttpException;
        }
    }

    /**
     * Sem patients.view nem medical-records.full-access, só os pacientes que atendeu.
     */
    private function ensureCanReadClient(User $actor, User $client): void
    {
        if ($this->readsWholeClinic($actor)) {
            return;
        }

        if (! $this->records->professionalHasAttended($actor->id, $client->id)) {
            throw new NotFoundHttpException;
        }
    }

    private function readsWholeClinic(User $actor): bool
    {
        return $actor->can(PermissionName::PatientsView->value)
            || $actor->can(PermissionName::MedicalRecordsFullAccess->value);
    }

    /**
     * Mapeia os campos da requisição para os atributos do model User.
     */
    private function mapAttributes(array $data, string $cpf, array $extra = []): array
    {
        return array_merge([
            'name' => $data['full_name'],
            'cpf' => $cpf,
            'birth_date' => $data['birth_date'],
            'phone' => $data['phone'],
            'email' => $data['email'] ?? null,
            'gender' => Gender::from($data['gender']),
            'notes' => $data['notes'] ?? null,
            'guardian_name' => $data['guardian_name'] ?? null,
            'guardian_cpf' => isset($data['guardian_cpf']) ? Cpf::digits($data['guardian_cpf']) : null,
        ], $extra);
    }
}
