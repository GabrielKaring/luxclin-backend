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
            'token_hash' => hash('sha256', $data->token),
            'terms_version' => $data->termsVersion,
            'terms_accepted_at' => $data->termsAcceptedAt,
            'terms_accepted_ip' => $data->termsAcceptedIp,
            'expires_at' => $data->expiresAt,
        ]);
    }
}
