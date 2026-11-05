<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Services\Clinic\ClinicRegistrationService;
use Carbon\CarbonInterface;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Leva para fora da requisição tudo o que depende de o endereço já ter conta.
 */
class ProcessClinicRegistration implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable;

    public function __construct(
        public readonly string $clinicName,
        public readonly string $ownerName,
        public readonly string $email,
        public readonly string $acceptedFromIp,
        public readonly CarbonInterface $acceptedAt,
    ) {}

    public function handle(ClinicRegistrationService $registration): void
    {
        $registration->process($this->clinicName, $this->ownerName, $this->email, $this->acceptedFromIp, $this->acceptedAt);
    }
}
