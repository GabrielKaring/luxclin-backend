<?php

declare(strict_types=1);

namespace App\Rules;

use App\Repositories\Contracts\ProcedureRepositoryInterface;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;

class IsActiveClinicProcedure implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value) || ! Str::isUuid($value)) {
            $fail('Procedimento não encontrado ou inativo.');

            return;
        }

        $clinicId = Auth::guard('api')->user()?->clinic_id;

        if ($clinicId === null) {
            $fail('Sessão inválida.');

            return;
        }

        if (app(ProcedureRepositoryInterface::class)->findActiveForClinic($clinicId, $value) === null) {
            $fail('Procedimento não encontrado ou inativo.');
        }
    }
}
