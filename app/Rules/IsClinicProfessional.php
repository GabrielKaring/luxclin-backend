<?php

declare(strict_types=1);

namespace App\Rules;

use App\Repositories\Contracts\UserRepositoryInterface;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;

class IsClinicProfessional implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value) || ! Str::isUuid($value)) {
            $fail('O usuário informado não possui o papel necessário nesta clínica.');

            return;
        }

        $clinicId = Auth::guard('api')->user()?->clinic_id;

        if ($clinicId === null) {
            $fail('Sessão inválida.');

            return;
        }

        if (! app(UserRepositoryInterface::class)->isProfessionalInClinic($value, $clinicId)) {
            $fail('O usuário informado não possui o papel necessário nesta clínica.');
        }
    }
}
