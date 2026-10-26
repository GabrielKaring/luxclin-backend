<?php

declare(strict_types=1);

namespace App\DTOs\Client;

readonly class ClientExportExpiry
{
    public function __construct(
        public int $expired,
        public int $failed,
    ) {}
}
