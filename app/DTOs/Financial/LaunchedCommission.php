<?php

declare(strict_types=1);

namespace App\DTOs\Financial;

readonly class LaunchedCommission
{
    public function __construct(
        public string $professionalId,
        public string $professionalName,
        public ?string $amount,
    ) {}
}
