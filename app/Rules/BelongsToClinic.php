<?php

declare(strict_types=1);

namespace App\Rules;

use App\Repositories\Contracts\ScopedByClinic;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;

/**
 * Garante que o registro referenciado pertence à clínica do usuário autenticado,
 * evitando referência cruzada entre tenants (ex.: agendar cliente/profissional
 * de outra clínica). A consulta fica no repositório do recurso, informado por
 * contrato no construtor.
 */
class BelongsToClinic implements ValidationRule
{
    /**
     * @param  class-string<ScopedByClinic>  $repository
     */
    public function __construct(private readonly string $repository) {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value) || ! Str::isUuid($value)) {
            $fail('O registro informado não pertence à sua clínica.');

            return;
        }

        $clinicId = Auth::guard('api')->user()?->clinic_id;

        if ($clinicId === null) {
            $fail('Sessão inválida.');

            return;
        }

        if (! app($this->repository)->existsInClinic($value, $clinicId)) {
            $fail('O registro informado não pertence à sua clínica.');
        }
    }
}
