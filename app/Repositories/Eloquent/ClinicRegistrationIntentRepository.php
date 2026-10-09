<?php

declare(strict_types=1);

namespace App\Repositories\Eloquent;

use App\DTOs\Clinic\ClinicRegistrationIntentData;
use App\Models\ClinicRegistrationIntent;
use App\Repositories\Contracts\ClinicRegistrationIntentRepositoryInterface;

class ClinicRegistrationIntentRepository implements ClinicRegistrationIntentRepositoryInterface
{
    public function create(ClinicRegistrationIntentData $data): ClinicRegistrationIntent
    {
        return ClinicRegistrationIntent::query()->create([
            'clinic_name' => $data->clinicName,
            'owner_name' => $data->ownerName,
            'email' => $data->email,
            'token_hash' => self::hash($data->token),
            'terms_version' => $data->termsVersion,
            'terms_accepted_at' => $data->termsAcceptedAt,
            'terms_accepted_ip' => $data->termsAcceptedIp,
            'expires_at' => $data->expiresAt,
        ]);
    }

    public function findByToken(string $token): ?ClinicRegistrationIntent
    {
        return ClinicRegistrationIntent::query()->where('token_hash', self::hash($token))->first();
    }

    private static function hash(string $token): string
    {
        return hash('sha256', $token);
    }
}
