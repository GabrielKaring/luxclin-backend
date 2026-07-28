<?php

declare(strict_types=1);

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Garante que o registro referenciado pertence à clínica do usuário autenticado,
 * evitando referência cruzada entre tenants (ex.: agendar cliente/profissional
 * de outra clínica). Assume que a tabela possui as colunas `clinic_id` e
 * `deleted_at` (SoftDeletes).
 */
class BelongsToClinic implements ValidationRule
{
    public function __construct(private readonly string $table) {}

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

        $exists = DB::table($this->table)
            ->where('id', $value)
            ->where('clinic_id', $clinicId)
            ->whereNull('deleted_at')
            ->exists();

        if (! $exists) {
            $fail('O registro informado não pertence à sua clínica.');
        }
    }
}
