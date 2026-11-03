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
            $warnings[] = $this->parser->problem(ClientImportField::Email, self::EMAIL_IN_USE, $row->raw['email'], $import->header, $import->mapping);
        }

        [$status, $errors] = $this->outcome($row, $cpf, $lookup);
        $lookup->remember($cpf, $line);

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

    /**
     * @return array{0: ClientImportRowStatus, 1: list<ClientImportProblem>}
     */
    private function outcome(ClientImportParsedRow $row, ?string $cpf, ClientImportBatchLookup $lookup): array
    {
        $firstLine = $lookup->firstLineOf($cpf);

        return match (true) {
            $lookup->isTaken($cpf) => [ClientImportRowStatus::Duplicated, [new ClientImportProblem(self::ALREADY_REGISTERED)]],
            $firstLine !== null => [ClientImportRowStatus::Duplicated, [new ClientImportProblem("CPF repetido na linha {$firstLine}")]],
            $row->errors !== [] => [ClientImportRowStatus::Rejected, $row->errors],
            default => [ClientImportRowStatus::Valid, []],
        };
    }
}
