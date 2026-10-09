<?php

declare(strict_types=1);

namespace App\Repositories\Contracts;

use App\DTOs\Clinic\ClinicRegistrationIntentData;
use App\Models\ClinicRegistrationIntent;
use Carbon\CarbonInterface;

interface ClinicRegistrationIntentRepositoryInterface
{
    /**
     * Guarda a intenção do endereço: a primeira cria a linha, as seguintes a
     * substituem, token incluído. Recebe o token em claro e persiste só o hash.
     */
    public function save(ClinicRegistrationIntentData $data): void;

    /**
     * Recebe o token em claro, como chega no link, procura pelo hash entre as
     * intenções ainda no prazo e trava a linha até o fim da transação.
     */
    public function findUnexpiredByTokenForUpdate(string $token, CarbonInterface $at): ?ClinicRegistrationIntent;

    public function delete(ClinicRegistrationIntent $intent): void;

    /**
     * @return int quantas intenções foram apagadas
     */
    public function deleteExpiredBy(CarbonInterface $at): int;
}
