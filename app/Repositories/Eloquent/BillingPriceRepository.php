<?php

declare(strict_types=1);

namespace App\Repositories\Eloquent;

use App\Enums\BillingInterval;
use App\Enums\PlanCode;
use App\Models\BillingPrice;
use App\Repositories\Contracts\BillingPriceRepositoryInterface;
use Illuminate\Support\Collection;

class BillingPriceRepository implements BillingPriceRepositoryInterface
{
    public function find(string $id): ?BillingPrice
    {
        return BillingPrice::query()->find($id);
    }

    public function activeFor(PlanCode $plan, BillingInterval $interval, bool $founder): ?BillingPrice
    {
        return BillingPrice::query()
            ->where('plan', $plan)
            ->where('interval', $interval)
            ->where('founder', $founder)
            ->where('active', true)
            ->latest()
            ->first();
    }

    public function findByGatewayProduct(string $productId): ?BillingPrice
    {
        return BillingPrice::query()->where('gateway_product_id', $productId)->first();
    }

    public function activeWithoutGatewayProduct(): Collection
    {
        return BillingPrice::query()
            ->where('active', true)
            ->whereNull('gateway_product_id')
            ->orderBy('external_id')
            ->get();
    }

    public function linkGatewayProduct(BillingPrice $price, string $productId): BillingPrice
    {
        $price->update(['gateway_product_id' => $productId]);

        return $price;
    }
}
