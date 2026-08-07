<?php

declare(strict_types=1);

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * Período de competência no formato YYYY-MM, como gravado na coluna `period`
 * das comissões. O mês é validado de fato (01 a 12) porque `2026-13` passaria
 * por um regex de dois dígitos e devolveria lista vazia em vez de 422.
 */
class ValidPeriod implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value) || preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $value) !== 1) {
            $fail('O período deve estar no formato YYYY-MM (ex.: 2026-05).');
        }
    }
}
