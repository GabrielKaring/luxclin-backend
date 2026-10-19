<?php

declare(strict_types=1);

namespace App\DTOs\Clinic;

use App\Models\Clinic;
use App\Models\User;

readonly class ProvisionedClinicData
{
    public function __construct(
        public Clinic $clinic,
        public User $owner,
        public string $invitationUrl,
    ) {}
}
