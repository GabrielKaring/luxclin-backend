<?php

declare(strict_types=1);

namespace App\Rules;

use App\Repositories\Contracts\UserRepositoryInterface;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * Garante que o e-mail não está em uso por outro usuário.
 *
 * Considera também os registros soft-deleted: o índice users_email_unique conta
 * os removidos, então a validação precisa contá-los para devolver 422 em vez de
 * deixar a escrita estourar 500.
 */
class UniqueEmail implements ValidationRule
{
    /**
     * @param  string|null  $ignoreId  Usuário a desconsiderar (o próprio, na edição).
     */
    public function __construct(private readonly ?string $ignoreId = null) {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value)) {
            return;
        }

        $inUse = app(UserRepositoryInterface::class)
            ->emailExistsIncludingTrashed($value, $this->ignoreId);

        if ($inUse) {
            $fail('Este e-mail já está em uso.');
        }
    }
}
