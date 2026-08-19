<?php

declare(strict_types=1);

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * Valida a sigla de unidade federativa contra as 27 existentes.
 *
 * Aceita em qualquer caixa — quem grava normaliza para maiúsculas.
 */
class ValidUf implements ValidationRule
{
    /** @var list<string> */
    private const UFS = [
        'AC', 'AL', 'AP', 'AM', 'BA', 'CE', 'DF', 'ES', 'GO',
        'MA', 'MT', 'MS', 'MG', 'PA', 'PB', 'PR', 'PE', 'PI',
        'RJ', 'RN', 'RS', 'RO', 'RR', 'SC', 'SP', 'SE', 'TO',
    ];

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value) || ! in_array(mb_strtoupper($value), self::UFS, true)) {
            $fail('O :attribute informado não é uma unidade federativa válida.');
        }
    }
}
