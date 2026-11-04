<?php

declare(strict_types=1);

namespace App\Rules;

use App\Services\Ml\ProcedureSequenceMaterializationService;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * A data de corte só serve para medir desfecho quando o horizonte inteiro depois dela já passou:
 * antes disso, quem ainda vai voltar dentro da janela apareceria como quem não voltou.
 */
class OutcomeWindowClosed implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value)) {
            return;
        }

        $horizonDays = ProcedureSequenceMaterializationService::HORIZON_DAYS;
        $windowEnd = CarbonImmutable::createFromFormat('!Y-m-d', $value)->addDays($horizonDays);

        if ($windowEnd->greaterThan(CarbonImmutable::today())) {
            $fail("O campo feature_date precisa ter ao menos {$horizonDays} dias, para que a janela do desfecho já tenha fechado.");
        }
    }
}
