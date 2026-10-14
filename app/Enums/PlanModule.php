<?php

declare(strict_types=1);

namespace App\Enums;

enum PlanModule: string
{
    case Financial = 'financial';

    case ClientPortal = 'client_portal';

    case PredictiveAnalytics = 'predictive_analytics';

    public function label(): string
    {
        return match ($this) {
            self::Financial => 'Financeiro',
            self::ClientPortal => 'Portal do cliente',
            self::PredictiveAnalytics => 'Análise preditiva',
        };
    }

    public function requiredPlan(): PlanCode
    {
        return match ($this) {
            self::Financial, self::ClientPortal => PlanCode::Profissional,
            self::PredictiveAnalytics => PlanCode::Premium,
        };
    }
}
