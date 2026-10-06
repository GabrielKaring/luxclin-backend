<?php

declare(strict_types=1);

namespace App\Rules;

use App\Enums\PermissionName;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

class MatrixPermission implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $permission = is_string($value) ? PermissionName::tryFrom($value) : null;

        if ($permission === null || ! $permission->inMatrix()) {
            $fail('A permissão informada não faz parte da matriz de permissões da equipe.');
        }
    }
}
