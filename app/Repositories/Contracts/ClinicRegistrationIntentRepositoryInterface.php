<?php

declare(strict_types=1);

namespace App\Repositories\Contracts;

use App\DTOs\Clinic\ClinicRegistrationIntentData;
use App\Models\ClinicRegistrationIntent;

interface ClinicRegistrationIntentRepositoryInterface
{
    /**
     * Guarda a intenção aceita. Recebe o token em claro e persiste só o hash.
     */
    public function create(ClinicRegistrationIntentData $data): ClinicRegistrationIntent;

    /**
     * Recebe o token em claro, como chega no link, e procura pelo hash.
     */
    public function findByToken(string $token): ?ClinicRegistrationIntent;
}
