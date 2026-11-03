<?php

declare(strict_types=1);

namespace App\Services\Client;

use App\DTOs\Client\ClientImportParsedRow;
use App\DTOs\Client\ClientImportProblem;
use App\Enums\ClientImportField;
use App\Enums\Gender;
use App\Rules\ClientFieldRules;
use App\Support\ClientImportTemplate;
use App\Support\Cpf;
use App\Support\Email;
use App\Support\Phone;
use App\Support\SpreadsheetDate;
use Illuminate\Support\Facades\Validator;

final class ClientImportRowParser
{
    private const EXAMPLE_ROW = 'Linha de exemplo do modelo: apague antes de importar';

    private const MINOR_WITHOUT_GUARDIAN = 'menor de 18 anos sem responsável';

    private const UNMAPPED = 'sem coluna associada';

    /**
     * @param  list<string>  $cells
     * @param  list<string>  $header
     * @param  array<string, int>  $mapping
     */
    public function parse(array $cells, array $header, array $mapping, ?Gender $defaultGender): ClientImportParsedRow
    {
        $raw = [];

        foreach (ClientImportField::cases() as $field) {
            $index = $mapping[$field->value] ?? null;
            $cell = $index !== null ? ($cells[$index] ?? '') : '';
            $raw[$field->value] = $cell !== '' ? $cell : null;
        }

        $motives = $this->unmappedMotives($mapping);
        $payload = [
            'full_name' => $raw['full_name'],
            'cpf' => $this->cpf($raw['cpf'], ClientImportField::Cpf, $motives),
            'birth_date' => $this->birthDate($raw['birth_date'], $motives),
            'phone' => $this->phone($raw['phone'], $motives),
            'email' => $raw['email'] !== null ? Email::normalize($raw['email']) : null,
            'gender' => $this->gender($raw['gender'], $defaultGender, $motives),
            'notes' => $raw['notes'],
            'guardian_name' => $raw['guardian_name'],
            'guardian_cpf' => $this->cpf($raw['guardian_cpf'], ClientImportField::GuardianCpf, $motives),
        ];

        $motives += $this->ruleMotives($payload, array_keys($motives));

        if (! array_key_exists(ClientImportField::BirthDate->value, $motives)) {
            foreach (GuardianRequirement::missingFields($payload) as $field) {
                $motives[$field] ??= self::MINOR_WITHOUT_GUARDIAN;
            }
        }

        $isExample = ClientImportTemplate::isExampleCpf($payload['cpf']);
        $errors = $isExample ? [new ClientImportProblem(self::EXAMPLE_ROW)] : [];

        foreach (ClientImportField::cases() as $field) {
            if (array_key_exists($field->value, $motives)) {
                $errors[] = $this->problem($field, $motives[$field->value], $raw[$field->value], $header, $mapping);
            }
        }

        return new ClientImportParsedRow($raw, $payload, $errors, $isExample);
    }

    /**
     * @param  list<string>  $header
     * @param  array<string, int>  $mapping
     */
    public function problem(ClientImportField $field, string $motive, ?string $value, array $header, array $mapping): ClientImportProblem
    {
        $column = $mapping[$field->value] ?? null;

        return new ClientImportProblem(
            message: "{$field->label()}: {$motive}",
            column: $column,
            header: $column !== null ? ($header[$column] ?? null) : null,
            field: $field,
            value: $value,
        );
    }

    /**
     * @param  array<string, int>  $mapping
     * @return array<string, string>
     */
    private function unmappedMotives(array $mapping): array
    {
        $motives = [];

        foreach (ClientImportField::requiredWithoutColumn($mapping) as $field) {
            $motives[$field->value] = self::UNMAPPED;
        }

        return $motives;
    }

    /**
     * @param  array<string, string>  $motives
     */
    private function cpf(?string $value, ClientImportField $field, array &$motives): ?string
    {
        if ($value === null) {
            return null;
        }

        $cpf = Cpf::fromSpreadsheet($value);

        if ($cpf === null) {
            $motives[$field->value] = "CPF inválido ({$value})";
        }

        return $cpf;
    }

    /**
     * @param  array<string, string>  $motives
     */
    private function birthDate(?string $value, array &$motives): ?string
    {
        if ($value === null) {
            return null;
        }

        if (SpreadsheetDate::hasTwoDigitYear($value)) {
            $motives[ClientImportField::BirthDate->value] = 'ano com 2 dígitos';

            return null;
        }

        $date = SpreadsheetDate::parse($value);

        if ($date === null) {
            $motives[ClientImportField::BirthDate->value] = 'data inválida';

            return null;
        }

        return $date->toDateString();
    }

    /**
     * @param  array<string, string>  $motives
     */
    private function phone(?string $value, array &$motives): ?string
    {
        if ($value === null) {
            return null;
        }

        $phone = Phone::normalize($value);

        if ($phone === null) {
            $motives[ClientImportField::Phone->value] = 'inválido';
        }

        return $phone;
    }

    /**
     * @param  array<string, string>  $motives
     */
    private function gender(?string $value, ?Gender $default, array &$motives): ?string
    {
        if ($value === null) {
            return $default?->value;
        }

        $gender = Gender::fromSpreadsheet($value);

        if ($gender === null) {
            $motives[ClientImportField::Gender->value] = 'inválido';
        }

        return $gender?->value;
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  list<string>  $alreadyFailed
     * @return array<string, string>
     */
    private function ruleMotives(array $payload, array $alreadyFailed): array
    {
        $rules = array_diff_key(ClientFieldRules::rules(), array_flip($alreadyFailed));
        $motives = [];

        $validator = Validator::make($payload, $rules);

        if ($validator->passes()) {
            return [];
        }

        foreach ($validator->failed() as $field => $failures) {
            $rule = array_key_first($failures);
            $motives[$field] = $this->ruleMotive($rule, $failures[$rule]);
        }

        return $motives;
    }

    /**
     * @param  list<string>  $parameters
     */
    private function ruleMotive(string $rule, array $parameters): string
    {
        return match ($rule) {
            'Required' => 'ausente',
            'Max' => "mais de {$parameters[0]} caracteres",
            'Before' => 'precisa ser anterior a hoje',
            default => 'inválido',
        };
    }
}
