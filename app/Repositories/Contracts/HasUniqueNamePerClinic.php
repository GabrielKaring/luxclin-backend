<?php

declare(strict_types=1);

namespace App\Repositories\Contracts;

/**
 * Contrato dos repositórios cujo recurso tem nome único dentro da clínica
 * (ver App\Rules\UniqueNameInClinic).
 */
interface HasUniqueNamePerClinic
{
    /**
     * Indica se já existe outro registro com esse nome na clínica.
     *
     * @param  string|null  $ignoreId  Registro a desconsiderar (o próprio, na edição).
     */
    public function nameExistsInClinic(string $name, string $clinicId, ?string $ignoreId = null): bool;
}
