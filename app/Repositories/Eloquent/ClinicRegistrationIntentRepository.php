<?php

declare(strict_types=1);

namespace App\Repositories\Eloquent;

use App\DTOs\Clinic\ClinicRegistrationIntentData;
use App\Models\ClinicRegistrationIntent;
use App\Repositories\Contracts\ClinicRegistrationIntentRepositoryInterface;
use App\Support\Email;
use Carbon\CarbonInterface;

class ClinicRegistrationIntentRepository implements ClinicRegistrationIntentRepositoryInterface
{
    private const REPLACED_ON_RESUBMIT = [
        'clinic_name',
        'owner_name',
        'token_hash',
        'terms_version',
        'terms_accepted_at',
        'terms_accepted_ip',
        'expires_at',
    ];

    public function save(ClinicRegistrationIntentData $data): void
    {
        ClinicRegistrationIntent::query()->upsert([[
            'clinic_name' => $data->clinicName,
            'owner_name' => $data->ownerName,
            'email' => Email::normalize($data->email),
            'token_hash' => self::hash($data->token),
            'terms_version' => $data->termsVersion,
            'terms_accepted_at' => $data->termsAcceptedAt,
            'terms_accepted_ip' => $data->termsAcceptedIp,
            'expires_at' => $data->expiresAt,
        ]], ['email'], self::REPLACED_ON_RESUBMIT);
    }

    public function findUnexpiredByTokenForUpdate(string $token, CarbonInterface $at): ?ClinicRegistrationIntent
    {
        return ClinicRegistrationIntent::query()
            ->where('token_hash', self::hash($token))
            ->where('expires_at', '>', $at)
            ->lockForUpdate()
            ->first();
    }

    public function delete(ClinicRegistrationIntent $intent): void
    {
        $intent->delete();
    }

    public function deleteExpiredBy(CarbonInterface $at): int
    {
        return ClinicRegistrationIntent::query()->where('expires_at', '<=', $at)->delete();
    }

    private static function hash(string $token): string
    {
        return hash('sha256', $token);
    }
}
