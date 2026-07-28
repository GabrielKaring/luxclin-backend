<?php

declare(strict_types=1);

namespace App\Rules;

use App\Repositories\Contracts\HasUniqueNamePerClinic;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Support\Facades\Auth;

/**
 * Garante que o nome não está em uso por outro registro do mesmo recurso dentro
 * da clínica do usuário autenticado. A consulta fica no repositório do recurso,
 * informado por contrato no construtor.
 */
class UniqueNameInClinic implements ValidationRule
{
    /**
     * @param  class-string<HasUniqueNamePerClinic>  $repository
     * @param  string|null  $ignoreId  Registro a desconsiderar (o próprio, na edição).
     */
    public function __construct(
        private readonly string $repository,
        private readonly ?string $ignoreId = null,
    ) {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value)) {
            return;
        }

        $clinicId = Auth::guard('api')->user()?->clinic_id;

        if ($clinicId === null) {
            $fail('Sessão inválida.');

            return;
        }

        if (app($this->repository)->nameExistsInClinic($value, $clinicId, $this->ignoreId)) {
            $fail('Já existe um registro com esse nome nesta clínica.');
        }
    }
}
