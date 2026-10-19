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
        ['luxclin-essencial-mensal-v1', PlanCode::Essencial, BillingInterval::Monthly, 14700, false],
        ['luxclin-essencial-anual-v1', PlanCode::Essencial, BillingInterval::Annual, 147000, false],
        ['luxclin-profissional-mensal-v1', PlanCode::Profissional, BillingInterval::Monthly, 24700, false],
        ['luxclin-profissional-anual-v1', PlanCode::Profissional, BillingInterval::Annual, 247000, false],
        ['luxclin-essencial-mensal-fundadora-v1', PlanCode::Essencial, BillingInterval::Monthly, 7350, true],
        ['luxclin-essencial-anual-fundadora-v1', PlanCode::Essencial, BillingInterval::Annual, 73500, true],
        ['luxclin-profissional-mensal-fundadora-v1', PlanCode::Profissional, BillingInterval::Monthly, 12350, true],
        ['luxclin-profissional-anual-fundadora-v1', PlanCode::Profissional, BillingInterval::Annual, 123500, true],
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
