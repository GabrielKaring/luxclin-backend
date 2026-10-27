<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Enums\BillingInterval;
use App\Enums\PlanCode;
use App\Models\BillingPrice;
use Illuminate\Database\Seeder;

class BillingPriceSeeder extends Seeder
{
    private const PRICES = [
        ['luxclin-essencial-mensal-v2', PlanCode::Essencial, BillingInterval::Monthly, 12700, false],
        ['luxclin-essencial-anual-v2', PlanCode::Essencial, BillingInterval::Annual, 127200, false],
        ['luxclin-profissional-mensal-v2', PlanCode::Profissional, BillingInterval::Monthly, 17700, false],
        ['luxclin-profissional-anual-v2', PlanCode::Profissional, BillingInterval::Annual, 177600, false],
        ['luxclin-essencial-mensal-fundadora-v2', PlanCode::Essencial, BillingInterval::Monthly, 6350, true],
        ['luxclin-essencial-anual-fundadora-v2', PlanCode::Essencial, BillingInterval::Annual, 63600, true],
        ['luxclin-profissional-mensal-fundadora-v2', PlanCode::Profissional, BillingInterval::Monthly, 8850, true],
        ['luxclin-profissional-anual-fundadora-v2', PlanCode::Profissional, BillingInterval::Annual, 88800, true],
        ['luxclin-premium-mensal-v1', PlanCode::Premium, BillingInterval::Monthly, 49700, false],
        ['luxclin-premium-anual-v1', PlanCode::Premium, BillingInterval::Annual, 496800, false],
    ];

    public function run(): void
    {
        foreach (self::PRICES as [$externalId, $plan, $interval, $amountCents, $founder]) {
            BillingPrice::query()->firstOrCreate(['external_id' => $externalId], [
                'plan' => $plan,
                'interval' => $interval,
                'amount_cents' => $amountCents,
                'founder' => $founder,
                'active' => true,
            ]);
        }
    }
}
