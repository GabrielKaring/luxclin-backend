<?php

declare(strict_types=1);

namespace App\Services\Settings;

use App\Enums\PermissionModule;
use App\Enums\PlanCode;

final readonly class MatrixModule
{
    public function __construct(
        public PermissionModule $module,
        public ?PlanCode $requiredPlan,
    ) {}
}
