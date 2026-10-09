<?php

declare(strict_types=1);

namespace App\Repositories\Eloquent;

use App\DTOs\Portal\PortalRegistrationIntentData;
use App\Models\PortalRegistrationIntent;
use App\Repositories\Contracts\PortalRegistrationIntentRepositoryInterface;
use Carbon\CarbonInterface;

class PortalRegistrationIntentRepository implements PortalRegistrationIntentRepositoryInterface
{
    private const REPLACED_ON_RESUBMIT = [
        'name',
        'cpf',
        'phone',
        'token_hash',
        'expires_at',
    ];

    public function save(PortalRegistrationIntentData $data): void
    {
        PortalRegistrationIntent::query()->upsert([[
            'clinic_id' => $data->clinicId,
            'name' => $data->name,
            'email' => $data->email,
            'cpf' => $data->cpf,
            'phone' => $data->phone,
            'token_hash' => hash('sha256', $data->token),
            'expires_at' => $data->expiresAt,
        ]], ['clinic_id', 'email'], self::REPLACED_ON_RESUBMIT);
    }

    public function deleteExpiredBy(CarbonInterface $at): int
    {
        return PortalRegistrationIntent::query()->where('expires_at', '<=', $at)->delete();
    }
}
