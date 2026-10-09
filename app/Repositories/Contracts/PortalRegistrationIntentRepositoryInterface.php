<?php

declare(strict_types=1);

namespace App\Repositories\Contracts;

use App\DTOs\Portal\PortalRegistrationIntentData;
use Carbon\CarbonInterface;

interface PortalRegistrationIntentRepositoryInterface
{
    public function save(PortalRegistrationIntentData $data): void;

    /**
     * @return int quantas intenções foram apagadas
     */
    public function deleteExpiredBy(CarbonInterface $at): int;
}
