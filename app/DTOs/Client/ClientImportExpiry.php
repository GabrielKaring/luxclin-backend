<?php

declare(strict_types=1);

namespace App\DTOs\Client;

readonly class ClientImportExpiry
{
    public function __construct(
        public int $expired,
        public int $filesPending,
    ) {}
}
