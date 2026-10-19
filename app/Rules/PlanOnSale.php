<?php

declare(strict_types=1);

namespace App\Rules;

use App\Enums\PlanCode;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

class PlanOnSale implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $plan = is_string($value) ? PlanCode::tryFrom($value) : null;

        if ($plan !== null && ! $plan->isSellable()) {
            $fail('Este plano ainda não está à venda.');
        }
    }
}
