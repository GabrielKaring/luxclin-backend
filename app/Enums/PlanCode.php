<?php

declare(strict_types=1);

namespace App\Enums;

enum PlanCode: string
{
    case Essencial = 'essencial';

    case Profissional = 'profissional';

    case Premium = 'premium';

    public function label(): string
    {
        return match ($this) {
            self::Essencial => 'Essencial',
            self::Profissional => 'Profissional',
            self::Premium => 'Premium',
        };
    }

    public static function sellable(): array
    {
        return array_values(array_filter(self::cases(), fn (self $plan): bool => $plan->isSellable()));
    }

    public function isSellable(): bool
    {
        return match ($this) {
            self::Essencial, self::Profissional => true,
            self::Premium => false,
        };
    }

    public function modules(): array
    {
        return match ($this) {
            self::Essencial => [],
            self::Profissional => [PlanModule::Financial, PlanModule::ClientPortal],
            self::Premium => PlanModule::cases(),
        };
    }
}
