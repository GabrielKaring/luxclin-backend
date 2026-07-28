<?php

declare(strict_types=1);

namespace App\Rules;

use App\Repositories\Contracts\UserRepositoryInterface;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;

/**
 * Garante que o usuário referenciado possui algum dos papéis informados dentro
 * da clínica do usuário autenticado. Clientes, recepcionistas e profissionais
 * são linhas da mesma tabela `users`, então pertencer à clínica não basta quando
 * o vínculo tem peso de autorização (ex.: profissionais habilitados a um
 * procedimento).
 */
class HasRoleInClinic implements ValidationRule
{
    /** @var list<string> */
    private readonly array $roles;

    public function __construct(string ...$roles)
    {
        $this->roles = array_values($roles);
    }

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        // Valor fora do formato uuid não pode chegar à consulta: a coluna é uuid
        // e o Postgres estouraria com 22P02 (500 em vez de 422). Reprovar aqui
        // mantém a regra autossuficiente, sem depender do `uuid` no campo.
        if (! is_string($value) || ! Str::isUuid($value)) {
            $fail('O usuário informado não possui o papel necessário nesta clínica.');

            return;
        }

        $clinicId = Auth::guard('api')->user()?->clinic_id;

        if ($clinicId === null) {
            $fail('Sessão inválida.');

            return;
        }

        $hasRole = app(UserRepositoryInterface::class)
            ->hasRoleInClinic((string) $value, $clinicId, $this->roles);

        if (! $hasRole) {
            $fail('O usuário informado não possui o papel necessário nesta clínica.');
        }
    }
}
