<?php

declare(strict_types=1);

namespace App\Support;

use App\Enums\ClientImportField;
use App\Enums\Gender;

final class ClientImportTemplate
{
    public const EXAMPLE_CPFS = ['90000000175', '90000000256', '90000000337'];

    public const FILE_NAME = 'modelo-importacao-pacientes.csv';

    private const ADULT_NAME = 'Fernanda Lima Souza';

    public static function isExampleCpf(?string $cpf): bool
    {
        return in_array($cpf, self::EXAMPLE_CPFS, true);
    }

    public static function render(): string
    {
        $document = (new CsvDocument)->row(array_map(
            static fn (ClientImportField $field): string => $field->label(),
            ClientImportField::cases(),
        ));

        foreach (self::examples() as $example) {
            $document->row(array_map(
                static fn (ClientImportField $field): ?string => $example[$field->value] ?? null,
                ClientImportField::cases(),
            ));
        }

        return $document->render();
    }

    /**
     * @return list<array<string, string|null>>
     */
    private static function examples(): array
    {
        [$adult, $minor, $withoutEmail] = array_map(static fn (string $cpf): ?string => Cpf::format($cpf), self::EXAMPLE_CPFS);

        return [
            [
                ClientImportField::FullName->value => self::ADULT_NAME,
                ClientImportField::Cpf->value => $adult,
                ClientImportField::BirthDate->value => '15/03/1985',
                ClientImportField::Phone->value => '(48) 99876-5432',
                ClientImportField::Email->value => 'fernanda.souza@exemplo.com.br',
                ClientImportField::Gender->value => Gender::Female->label(),
                ClientImportField::Notes->value => 'Prefere atendimento pela manhã',
            ],
            [
                ClientImportField::FullName->value => 'Lucas Lima Souza',
                ClientImportField::Cpf->value => $minor,
                ClientImportField::BirthDate->value => '12/08/2023',
                ClientImportField::Phone->value => '(48) 99876-5432',
                ClientImportField::Gender->value => Gender::Male->label(),
                ClientImportField::GuardianName->value => self::ADULT_NAME,
                ClientImportField::GuardianCpf->value => $adult,
            ],
            [
                ClientImportField::FullName->value => 'José Carlos Ferreira',
                ClientImportField::Cpf->value => $withoutEmail,
                ClientImportField::BirthDate->value => '02/07/1958',
                ClientImportField::Phone->value => '(11) 3456-7890',
                ClientImportField::Gender->value => Gender::Male->label(),
            ],
        ];
    }
}
