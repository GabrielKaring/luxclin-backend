<?php

declare(strict_types=1);

namespace App\Rules;

use App\Enums\CommissionType;
use Closure;
use Illuminate\Contracts\Validation\DataAwareRule;
use Illuminate\Contracts\Validation\ValidationRule;

class ValidCommissionValue implements DataAwareRule, ValidationRule
{
    protected array $data = [];

    public function setData(array $data): static
    {
        $this->data = $data;

        return $this;
    }

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $rawType = $this->data['commission_type'] ?? null;
        $type = is_string($rawType) ? CommissionType::tryFrom($rawType) : null;
        $value = (float) $value;
        $price = (float) ($this->data['price'] ?? 0);

        if ($type === null) {
            return;
        }

        if ($type === CommissionType::Percentage && $value > 100) {
            $fail('O valor de comissão percentual não pode ultrapassar 100%.');
        }

        if ($type === CommissionType::Fixed && $price > 0 && $value >= $price) {
            $fail('A comissão fixa deve ser menor que o preço do procedimento.');
        }
    }
}
