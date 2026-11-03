<?php

declare(strict_types=1);

namespace App\Services\Client;

use App\Enums\ClientImportField;
use App\Enums\ClientImportRowStatus;
use App\Enums\ClientUniqueConstraint;
use App\Models\ClientImport;
use App\Models\ClientImportRow;
use App\Repositories\Contracts\ClientImportRowRepositoryInterface;
use App\Repositories\Contracts\ClientRepositoryInterface;
use App\Repositories\Contracts\UserRepositoryInterface;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Spatie\Activitylog\Facades\CauserResolver;
use Spatie\Permission\PermissionRegistrar;

final class ClientImportBatchImporter
{
    public function __construct(
        private readonly ClientImportRowRepositoryInterface $rows,
        private readonly ClientRepositoryInterface $clients,
        private readonly UserRepositoryInterface $users,
        private readonly ClientImportRowClassifier $classifier,
        private readonly PermissionRegistrar $permissions,
    ) {}

    /**
     * @param  Collection<int, ClientImportRow>  $batch
     */
    public function import(ClientImport $import, Collection $batch): void
    {
        $lookup = new ClientImportBatchLookup(
            $this->clients->cpfsTakenInClinic($import->clinic_id, $batch->pluck('cpf')->filter()->values()->all()),
            $this->users->emailsTakenIncludingTrashed($batch->pluck('payload.email')->filter()->values()->all()),
        );
        $teamBefore = $this->permissions->getPermissionsTeamId();
        CauserResolver::setCauser($import->requester);

        try {
            foreach ($batch as $row) {
                $this->rows->update($row, $this->importRow($import, $row, $lookup));
            }
        } finally {
            $this->permissions->setPermissionsTeamId($teamBefore);
            CauserResolver::setCauser(null);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function importRow(ClientImport $import, ClientImportRow $row, ClientImportBatchLookup $lookup): array
    {
        if ($lookup->isTaken($row->cpf)) {
            return $this->alreadyRegistered();
        }

        $payload = $row->payload;
        $warnings = $row->warnings;

        if ($lookup->isEmailInUse($payload['email'])) {
            [$payload, $warnings] = $this->withoutEmail($import, $row, $payload, $warnings);
        }

        return $this->createInSavepoint($import, $row, $payload, $warnings);
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  list<array<string, mixed>>  $warnings
     * @return array<string, mixed>
     */
    private function createInSavepoint(ClientImport $import, ClientImportRow $row, array $payload, array $warnings): array
    {
        try {
            $client = DB::transaction(fn () => $this->clients->create(ClientAttributes::of($payload, $payload['cpf'], [
                'clinic_id' => $import->clinic_id,
                'is_active' => true,
                'is_vip' => false,
            ])));
        } catch (UniqueConstraintViolationException $e) {
            return match (ClientUniqueConstraint::violatedBy($e)) {
                ClientUniqueConstraint::Cpf => $this->alreadyRegistered(),
                ClientUniqueConstraint::Email => $this->createInSavepoint($import, $row, ...$this->withoutEmail($import, $row, $payload, $warnings)),
                null => throw $e,
            };
        }

        return [
            'status' => ClientImportRowStatus::Imported,
            'client_id' => $client->id,
            'payload' => $payload,
            'warnings' => $warnings,
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  list<array<string, mixed>>  $warnings
     * @return array{0: array<string, mixed>, 1: list<array<string, mixed>>}
     */
    private function withoutEmail(ClientImport $import, ClientImportRow $row, array $payload, array $warnings): array
    {
        $column = $import->mapping[ClientImportField::Email->value] ?? null;
        $value = $column !== null ? ($row->values[$column] ?? null) : null;

        return [
            [...$payload, 'email' => null],
            [...$warnings, $this->classifier->emailInUse($import, $value)->toArray()],
        ];
    }

    /**
     * @return array{status: ClientImportRowStatus, errors: list<array<string, mixed>>}
     */
    private function alreadyRegistered(): array
    {
        return [
            'status' => ClientImportRowStatus::Duplicated,
            'errors' => [$this->classifier->alreadyRegistered()->toArray()],
        ];
    }
}
