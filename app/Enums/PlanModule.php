<?php

declare(strict_types=1);

namespace App\Enums;

enum PlanModule: string
{
    case Financial = 'financial';

    case ClientPortal = 'client_portal';

    case PredictiveAnalytics = 'predictive_analytics';
}
