<?php

declare(strict_types=1);

namespace App\Services\Settings;

final readonly class PermissionMatrix
{
    public function __construct(
        public array $modules,
        public array $roles,
    ) {}
}
