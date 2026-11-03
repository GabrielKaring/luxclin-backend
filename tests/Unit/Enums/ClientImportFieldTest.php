<?php

declare(strict_types=1);

use App\Enums\ClientImportField;
use App\Services\Client\ClientExportService;

it('associa a coluna pelo sinônimo sem diferença de acento, caixa, pontuação ou espaço', function (string $title, ClientImportField $field): void {
    expect(ClientImportField::associate(['Coluna desconhecida', $title]))->toBe([$field->value => 1]);
})->with([
    ['  NOME COMPLETO ', ClientImportField::FullName],
    ['nome', ClientImportField::FullName],
    ['Paciente', ClientImportField::FullName],
    ['cliente', ClientImportField::FullName],
    ['cpf', ClientImportField::Cpf],
    ['Data de Nascimento', ClientImportField::BirthDate],
    ['nascimento', ClientImportField::BirthDate],
    ['Data nasc', ClientImportField::BirthDate],
    ['TELEFONE', ClientImportField::Phone],
    ['Celular', ClientImportField::Phone],
    ['Whats App', ClientImportField::Phone],
    ['fone', ClientImportField::Phone],
    ['E-mail', ClientImportField::Email],
    ['EMAIL', ClientImportField::Email],
    ['Genero', ClientImportField::Gender],
    ['sexo', ClientImportField::Gender],
    ['Responsavel', ClientImportField::GuardianName],
    ['CPF do Responsável', ClientImportField::GuardianCpf],
    ['Observações', ClientImportField::Notes],
    ['observacao', ClientImportField::Notes],
    ['Obs', ClientImportField::Notes],
]);

it('dá o campo à primeira coluna que casa e deixa sem par as que não casam', function (): void {
    expect(ClientImportField::associate(['Idade', 'Telefone', 'Celular', 'Nome']))
        ->toBe(['phone' => 1, 'full_name' => 3]);
});

it('associa o cabeçalho da exportação de pacientes aos campos que o cadastro aceita', function (): void {
    $header = (new ReflectionClassConstant(ClientExportService::class, 'HEADER'))->getValue();

    expect(ClientImportField::associate($header))->toBe([
        'full_name' => 0,
        'cpf' => 1,
        'birth_date' => 2,
        'phone' => 3,
        'email' => 4,
        'gender' => 5,
        'guardian_name' => 6,
        'guardian_cpf' => 7,
    ]);
});
