<?php

declare(strict_types=1);

namespace App\Rules;

use App\Repositories\Contracts\ClinicRepositoryInterface;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Support\Str;

/**
 * Garante que a clínica referenciada existe. Usada no registro público do
 * portal, onde não há usuário autenticado e portanto nenhum tenant a escopar —
 * é o próprio campo que escolhe a clínica.
 */
class ClinicExists implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value) || ! Str::isUuid($value)) {
            $fail('A clínica informada não existe.');

            return;
        }

        if (! app(ClinicRepositoryInterface::class)->exists($value)) {
            $fail('A clínica informada não existe.');
        }
    }
}
