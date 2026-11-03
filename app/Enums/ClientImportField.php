<?php

declare(strict_types=1);

namespace App\Enums;

use App\Support\TextKey;

enum ClientImportField: string
{
    case FullName = 'full_name';
    case Cpf = 'cpf';
    case BirthDate = 'birth_date';
    case Phone = 'phone';
    case Email = 'email';
    case Gender = 'gender';
    case GuardianName = 'guardian_name';
    case GuardianCpf = 'guardian_cpf';
    case Notes = 'notes';

    public function label(): string
    {
        return match ($this) {
            self::FullName => 'Nome completo',
            self::Cpf => 'CPF',
            self::BirthDate => 'Data de nascimento',
            self::Phone => 'Telefone',
            self::Email => 'E-mail',
            self::Gender => 'Gênero',
            self::GuardianName => 'Responsável',
            self::GuardianCpf => 'CPF do responsável',
            self::Notes => 'Observações',
        };
    }

    public function isRequired(): bool
    {
        return match ($this) {
            self::FullName, self::Cpf, self::BirthDate, self::Phone => true,
            self::Email, self::Gender, self::GuardianName, self::GuardianCpf, self::Notes => false,
        };
    }

    /**
     * @param  list<string>  $header
     * @return array<string, int>
     */
    public static function associate(array $header): array
    {
        $mapping = [];

        foreach ($header as $index => $title) {
            $field = self::fromHeader($title);

            if ($field !== null && ! array_key_exists($field->value, $mapping)) {
                $mapping[$field->value] = $index;
            }
        }

        return $mapping;
    }

    /**
     * @param  array<string, mixed>  $mapping
     * @return list<self>
     */
    public static function requiredWithoutColumn(array $mapping): array
    {
        return array_values(array_filter(
            self::cases(),
            static fn (self $field): bool => $field->isRequired() && ! array_key_exists($field->value, $mapping),
        ));
    }

    private static function fromHeader(string $title): ?self
    {
        $key = TextKey::of($title);

        foreach (self::cases() as $field) {
            foreach ($field->synonyms() as $synonym) {
                if (TextKey::of($synonym) === $key) {
                    return $field;
                }
            }
        }

        return null;
    }

    /**
     * @return list<string>
     */
    private function synonyms(): array
    {
        return match ($this) {
            self::FullName => ['Nome completo', 'Nome', 'Paciente', 'Cliente'],
            self::Cpf => ['CPF'],
            self::BirthDate => ['Data de nascimento', 'Nascimento', 'Data nasc.'],
            self::Phone => ['Telefone', 'Celular', 'WhatsApp', 'Fone'],
            self::Email => ['E-mail', 'Email'],
            self::Gender => ['Gênero', 'Sexo'],
            self::GuardianName => ['Responsável'],
            self::GuardianCpf => ['CPF do responsável'],
            self::Notes => ['Observações', 'Observação', 'Obs.'],
        };
    }
}
