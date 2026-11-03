<?php

declare(strict_types=1);

namespace App\Services\Client;

use App\DTOs\Client\ClientImportParsedRow;
use App\DTOs\Client\ClientImportProblem;
use App\Enums\ClientImportField;
use App\Enums\ClientImportRowStatus;
use App\Models\ClientImport;

final class ClientImportRowClassifier
{
    private const ALREADY_REGISTERED = 'Já cadastrado';

    private const EMAIL_IN_USE = 'e-mail não importado: endereço já em uso';

    public function __construct(private readonly ClientImportRowParser $parser) {}

    /**
     * @param  list<string>  $cells
     * @return array{client_import_id: string, clinic_id: string, line: int, values: list<string>, cpf: ?string, payload: array<string, mixed>, status: ClientImportRowStatus, errors: list<array<string, mixed>>, warnings: list<array<string, mixed>>}
     */
    public function classify(ClientImport $import, int $line, array $cells, ClientImportParsedRow $row, ClientImportBatchLookup $lookup): array
    {
        $cpf = $row->comparableCpf();
        $payload = $row->payload;
        $warnings = [];

        if ($lookup->isEmailInUse($row->email())) {
            $payload['email'] = null;
            $warnings[] = $this->emailInUse($import, $row->raw['email']);
        }

        [$status, $errors] = $this->outcome($row, $cpf, $lookup);
        $lookup->remember($cpf, $line);

        $repeatedAt = $status === ClientImportRowStatus::Valid && $payload['email'] !== null
            ? $lookup->claimEmail($payload['email'], $line)
            : null;

        if ($repeatedAt !== null) {
            $payload['email'] = null;
            $warnings[] = $this->problem($import, "repetido na linha {$repeatedAt}; a paciente será cadastrada sem e-mail", $row->raw['email']);
        }

        return [
            'client_import_id' => $import->id,
            'clinic_id' => $import->clinic_id,
            'line' => $line,
            'values' => $cells,
            'cpf' => $cpf,
            'payload' => $payload,
            'status' => $status,
            'errors' => array_map(static fn (ClientImportProblem $problem): array => $problem->toArray(), $errors),
            'warnings' => array_map(static fn (ClientImportProblem $problem): array => $problem->toArray(), $warnings),
        ];
    }

    public function alreadyRegistered(): ClientImportProblem
    {
        return new ClientImportProblem(self::ALREADY_REGISTERED);
    }

    public function emailInUse(ClientImport $import, ?string $value): ClientImportProblem
    {
        return $this->problem($import, self::EMAIL_IN_USE, $value);
    }

    private function problem(ClientImport $import, string $motive, ?string $value): ClientImportProblem
    {
        return $this->parser->problem(ClientImportField::Email, $motive, $value, $import->header, $import->mapping);
    }

    /**
     * @return array{0: ClientImportRowStatus, 1: list<ClientImportProblem>}
     */
    private function outcome(ClientImportParsedRow $row, ?string $cpf, ClientImportBatchLookup $lookup): array
    {
        $firstLine = $lookup->firstLineOf($cpf);

        return match (true) {
            $lookup->isTaken($cpf) => [ClientImportRowStatus::Duplicated, [$this->alreadyRegistered()]],
            $firstLine !== null => [ClientImportRowStatus::Duplicated, [new ClientImportProblem("CPF repetido na linha {$firstLine}")]],
            $row->errors !== [] => [ClientImportRowStatus::Rejected, $row->errors],
            default => [ClientImportRowStatus::Valid, []],
        };
    }
}
