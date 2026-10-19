<?php

declare(strict_types=1);

namespace App\Repositories\Contracts;

use App\DTOs\Portal\PortalRegistrationIntentData;
use App\Models\PortalRegistrationIntent;
use Carbon\CarbonInterface;

interface PortalRegistrationIntentRepositoryInterface
{
    public function save(PortalRegistrationIntentData $data): void;

    public function findUnexpiredByTokenForUpdate(string $token, CarbonInterface $at): ?PortalRegistrationIntent;

    public function delete(PortalRegistrationIntent $intent): void;

    /**
     * @return int quantas intenções foram apagadas
     */
    public function deleteExpiredBy(CarbonInterface $at): int;
}
