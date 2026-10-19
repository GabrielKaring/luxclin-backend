<?php

declare(strict_types=1);

namespace App\Rules;

use App\Support\Cnpj;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * Valida um CNPJ brasileiro pelos dígitos verificadores, numérico ou alfanumérico.
 *
 * Aceita com ou sem máscara e em qualquer caixa; letras fazem parte do documento e são preservadas.
 */
class ValidCnpj implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! Cnpj::isValid(is_string($value) ? $value : null)) {
            $fail('O :attribute informado não é um CNPJ válido.');
        }
    }
}
