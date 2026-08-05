<?php

declare(strict_types=1);

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

class AtLeastOneOpenWeekday implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_array($value)) {
            return;
        }

        $open = array_filter(
            $value,
            fn (mixed $day): bool => is_array($day)
                && filter_var($day['is_open'] ?? null, FILTER_VALIDATE_BOOL),
        );

        if ($open === []) {
            $fail('A clínica precisa atender em pelo menos um dia da semana.');
        }
    }
}
