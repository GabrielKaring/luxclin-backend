<?php

declare(strict_types=1);

namespace App\Enums;

enum PlanModule: string
{
    case Financial = 'financial';

    case ClientPortal = 'client_portal';

    case PredictiveAnalytics = 'predictive_analytics';

    // O menor plano que inclui o módulo; precisa concordar com PlanCode::modules().
    public function requiredPlan(): PlanCode
    {
        return match ($this) {
            self::Financial, self::ClientPortal => PlanCode::Profissional,
            self::PredictiveAnalytics => PlanCode::Premium,
        };
    }
}
