<?php

declare(strict_types=1);

namespace App\Enums;

enum CancellationReason: string
{
    case TooExpensive = 'too_expensive';

    case MissingFeatures = 'missing_features';

    case NotUsing = 'not_using';

    case SwitchingProvider = 'switching_provider';

    case ClosingBusiness = 'closing_business';

    case Other = 'other';
}
