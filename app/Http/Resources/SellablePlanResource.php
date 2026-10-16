<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Enums\PlanModule;
use App\Models\BillingPrice;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class SellablePlanResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'code' => $this->code->value,
            'name' => $this->code->label(),
            'modules' => array_map(fn (PlanModule $module): string => $module->value, $this->code->modules()),
            'recommended' => $this->recommended,
            'prices' => array_map(fn (BillingPrice $price): array => [
                'interval' => $price->interval->value,
                'amount_cents' => $price->amount_cents,
            ], $this->prices),
        ];
    }
}
