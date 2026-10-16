<?php

declare(strict_types=1);

namespace App\Services\Billing;

final readonly class ClinicBilling
{
    public function __construct(
        public bool $canManage,
        public ?string $contactName,
    ) {}
}
