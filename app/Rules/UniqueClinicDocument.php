<?php

declare(strict_types=1);

namespace App\Rules;

use App\Enums\ClinicDocumentRefusal;
use App\Repositories\Contracts\ClinicRepositoryInterface;
use App\Support\Cnpj;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * Garante que o CNPJ não pertence a outra clínica, compare com ou sem máscara.
 *
 * Conta também as clínicas removidas, que o índice único conta: sem isso o CNPJ
 * delas só seria recusado na escrita, depois de os outros campos passarem, e o
 * erro chegaria numa segunda tentativa em vez de junto com os demais.
 */
class UniqueClinicDocument implements ValidationRule
{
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
            $fail(ClinicDocumentRefusal::TAKEN->message());
        }
    }
}
