<?php

declare(strict_types=1);

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\DataAwareRule;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;

/**
 * Garante que o horário de fechamento é posterior ao de abertura — tanto na
 * janela padrão da clínica quanto em cada dia da grade semanal.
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
        $opening = Arr::get($this->data, $this->openingKeyFor($attribute));

        if (is_string($opening) && is_string($value) && $value <= $opening) {
            $fail('O horário de fechamento deve ser posterior ao de abertura.');
        }
    }

    /**
     * Chave da abertura que faz par com o fechamento validado.
     *
     * A regra vale no corpo raiz (janela padrão da clínica) e dentro de cada
     * linha da grade semanal (`business_hours.3.closing_time`); nos dois casos a
     * abertura a comparar é a do mesmo nível, não a da raiz.
     */
    private function openingKeyFor(string $attribute): string
    {
        $parent = Str::beforeLast($attribute, '.');

        return $parent === $attribute ? 'opening_time' : "{$parent}.opening_time";
    }
}
