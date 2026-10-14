<?php

declare(strict_types=1);

namespace App\Exceptions;

use App\Enums\PlanCode;
use App\Enums\PlanModule;
use RuntimeException;

class PlanModuleUnavailableException extends RuntimeException
{
    public function __construct(
        public readonly PlanModule $module,
    ) {
        parent::__construct("O plano da clínica não inclui o módulo {$module->value}.");
    }

    public function requiredPlan(): PlanCode
    {
        return $this->module->requiredPlan();
    }
}
