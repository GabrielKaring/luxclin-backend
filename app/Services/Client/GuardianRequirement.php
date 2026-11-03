<?php

declare(strict_types=1);

namespace App\Services\Client;

use Illuminate\Support\Carbon;

final class GuardianRequirement
{
    private const ADULT_AGE = 18;

    private const GUARDIAN_FIELDS = ['guardian_name', 'guardian_cpf'];

    /**
     * @param  array<string, mixed>  $data
     * @return list<string>
     */
    public static function missingFields(array $data): array
    {
        if (Carbon::parse($data['birth_date'])->age >= self::ADULT_AGE) {
            return [];
        }

        return array_values(array_filter(self::GUARDIAN_FIELDS, static fn (string $field): bool => empty($data[$field])));
    }
}
