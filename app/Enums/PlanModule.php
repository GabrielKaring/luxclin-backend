<?php

declare(strict_types=1);

namespace App\Enums;

use LogicException;

enum PlanModule: string
{
    case Financial = 'financial';

    case ClientPortal = 'client_portal';

    case PredictiveAnalytics = 'predictive_analytics';

    public function requiredPlan(): PlanCode
    {
        // Os planos estão declarados do menor para o maior: o primeiro que tem o módulo é o mínimo.
        foreach (PlanCode::cases() as $plan) {
            if (in_array($this, $plan->modules(), true)) {
                return $plan;
            }
        }

        throw new LogicException("Nenhum plano inclui o módulo {$this->value}.");
    }
}
