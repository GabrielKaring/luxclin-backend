<?php

declare(strict_types=1);

namespace App\Rules;

use App\Support\Cpf;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * Valida um CPF brasileiro pelos dígitos verificadores.
 *
 * Aceita CPF com ou sem máscara — apenas os dígitos são considerados.
 */
class ValidCpf implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! Cpf::isValid(is_string($value) ? $value : null)) {
            $fail('O :attribute informado não é um CPF válido.');
        }
    }
}
