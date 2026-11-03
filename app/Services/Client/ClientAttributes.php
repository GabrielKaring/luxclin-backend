<?php

declare(strict_types=1);

namespace App\Services\Client;

use App\Enums\Gender;
use App\Support\Cpf;

final class ClientAttributes
{
    /**
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>  $extra
     * @return array<string, mixed>
     */
    public static function of(array $data, string $cpf, array $extra = []): array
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
