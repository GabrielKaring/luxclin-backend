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
}
