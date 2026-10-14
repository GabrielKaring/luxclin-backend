<?php

declare(strict_types=1);

namespace App\Enums;

enum EquipmentOccupancyStatus: string
{
    case Inactive = 'inactive';

    case Maintenance = 'maintenance';

    case InUse = 'in_use';

    case Free = 'free';
}
