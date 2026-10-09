<?php

declare(strict_types=1);

namespace App\Rules;

use App\Repositories\Contracts\ClinicRepositoryInterface;
use App\Support\Cnpj;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * Garante que o CNPJ não pertence a outra clínica, compare com ou sem máscara.
 *
 * A mensagem não diz de quem é o documento: o passo é preenchido por quem acabou
 * de se cadastrar, e nome ou id da clínica que o detém seria dado de outro tenant.
 */
class UniqueClinicDocument implements ValidationRule
{
    public const MESSAGE = 'Este CNPJ já está cadastrado em outra clínica.';

    /**
     * @param  string|null  $ignoreId  Clínica a desconsiderar (a própria, ao reinformar o CNPJ).
     */
    public function __construct(private readonly ?string $ignoreId = null) {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value)) {
            return;
        }

        $taken = app(ClinicRepositoryInterface::class)
            ->documentExistsIncludingTrashed(Cnpj::normalize($value), $this->ignoreId);

        if ($taken) {
            $fail(self::MESSAGE);
        }
    }
}
