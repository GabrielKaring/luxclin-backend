<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Models\Clinic;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Spatie\Permission\PermissionRegistrar;

final class ClientImportCsv
{
    public const HEADER = ['Nome completo', 'CPF', 'Data de nascimento', 'Telefone', 'E-mail', 'Gênero', 'Responsável', 'CPF do responsável', 'Observações'];

    public const ADULT_BIRTH_DATE = '15/03/1990';

    public const PHONE = '(48) 99999-0000';

    /**
     * @param  array<string, string>  $overrides
     * @return list<string>
     */
    public static function row(int $seed, array $overrides = []): array
    {
        $cells = [
            'full_name' => "Paciente {$seed}",
            'cpf' => self::cpf($seed),
            'birth_date' => self::ADULT_BIRTH_DATE,
            'phone' => self::PHONE,
            'email' => '',
            'gender' => 'Feminino',
            'guardian_name' => '',
            'guardian_cpf' => '',
            'notes' => '',
            ...$overrides,
        ];

        return array_values($cells);
    }

    /**
     * @param  list<list<string>>  $rows
     * @param  list<string>  $header
     */
    public static function content(array $rows, array $header = self::HEADER): string
    {
        $lines = array_map(
            static fn (array $cells): string => implode(';', array_map(self::quote(...), $cells)),
            [$header, ...$rows],
        );

        return implode("\r\n", $lines)."\r\n";
    }

    /**
     * @param  list<list<string>>  $rows
     * @param  list<string>  $header
     */
    public static function upload(array $rows, array $header = self::HEADER, string $name = 'pacientes.csv'): UploadedFile
    {
        return UploadedFile::fake()->createWithContent($name, self::content($rows, $header));
    }

    /**
     * @param  list<list<string>>  $rows
     */
    public static function uploadOf(int $count, array $rows = []): UploadedFile
    {
        $all = $rows;

        for ($seed = count($rows) + 1; count($all) < $count; $seed++) {
            $all[] = self::row($seed);
        }

        return self::upload($all);
    }

    public static function cpf(int $seed): string
    {
        $base = str_pad((string) (100_000_000 + $seed), 9, '0', STR_PAD_LEFT);

        return self::withCheckDigits($base);
    }

    public static function withCheckDigits(string $base): string
    {
        $digits = $base;

        foreach ([10, 11] as $weight) {
            $sum = 0;

            foreach (str_split($digits) as $position => $digit) {
                $sum += (int) $digit * ($weight - $position);
            }

            $rest = ($sum * 10) % 11;
            $digits .= (string) ($rest === 10 ? 0 : $rest);
        }

        return $digits;
    }

    public static function member(Clinic $clinic, string $role): User
    {
        app(PermissionRegistrar::class)->setPermissionsTeamId($clinic->id);

        $user = User::factory()->create(['clinic_id' => $clinic->id, 'is_active' => true]);
        $user->assignRole($role);

        return $user;
    }

    private static function quote(string $cell): string
    {
        return str_contains($cell, ';') || str_contains($cell, '"')
            ? '"'.str_replace('"', '""', $cell).'"'
            : $cell;
    }
}
