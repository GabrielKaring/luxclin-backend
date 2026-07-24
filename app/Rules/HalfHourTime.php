<?php

declare(strict_types=1);

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * Garante que um horário (H:i) está na granularidade de 30 minutos usada pela
 * grade de slots — os minutos só podem ser 00 ou 30.
 */
class HalfHourTime implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value) || preg_match('/^([01]\d|2[0-3]):(00|30)$/', $value) !== 1) {
            $fail('O horário deve estar em intervalos de 30 minutos (ex.: 08:00 ou 08:30).');
        }
    }
}
