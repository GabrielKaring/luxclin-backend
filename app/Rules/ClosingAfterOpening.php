<?php

declare(strict_types=1);

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\DataAwareRule;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * Garante que o horário de fechamento é posterior ao de abertura da clínica.
 */
class ClosingAfterOpening implements DataAwareRule, ValidationRule
{
    /** @var array<string, mixed> */
    protected array $data = [];

    /**
     * @param  array<string, mixed>  $data
     */
    public function setData(array $data): static
    {
        $this->data = $data;

        return $this;
    }

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $opening = $this->data['opening_time'] ?? null;

        if (is_string($opening) && is_string($value) && $value <= $opening) {
            $fail('O horário de fechamento deve ser posterior ao de abertura.');
        }
    }
}
