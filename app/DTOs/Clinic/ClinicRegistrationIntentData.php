<?php

declare(strict_types=1);

namespace App\DTOs\Clinic;

use Carbon\CarbonInterface;

/**
 * Dados de uma intenção de cadastro prontos para persistir.
 *
 * O `token` viaja em claro até o repositório, que é quem o guarda como hash.
 */
readonly class ClinicRegistrationIntentData
{
    public function __construct(
        public string $clinicName,
        public string $ownerName,
        public string $email,
        public string $token,
        public string $termsVersion,
        public string $termsAcceptedIp,
        public CarbonInterface $termsAcceptedAt,
        public CarbonInterface $expiresAt,
    ) {}
}
