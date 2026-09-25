<?php

declare(strict_types=1);

namespace App\DTOs\Client;

readonly class ClientListItem
{
    public function __construct(
        public ClientListEntry $entry,
        public bool $isNew,
    ) {}
}
