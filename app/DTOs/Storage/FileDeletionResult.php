<?php

declare(strict_types=1);

namespace App\DTOs\Storage;

readonly class FileDeletionResult
{
    public function __construct(
        public int $deleted,
        public int $pending,
    ) {}
}
