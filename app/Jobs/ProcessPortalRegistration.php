<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Services\Auth\PortalRegistrationService;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class ProcessPortalRegistration implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable;

    public function __construct(
        public readonly string $clinicId,
        public readonly string $name,
        public readonly string $email,
        public readonly string $cpf,
        public readonly ?string $phone,
    ) {}

    public function handle(PortalRegistrationService $registration): void
    {
        $registration->process($this->clinicId, $this->name, $this->email, $this->cpf, $this->phone);
    }
}
