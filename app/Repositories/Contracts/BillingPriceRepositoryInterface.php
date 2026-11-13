<?php

declare(strict_types=1);

namespace App\Repositories\Contracts;

use App\Enums\BillingInterval;
use App\Enums\PlanCode;
use App\Models\BillingPrice;
use Illuminate\Support\Collection;

interface BillingPriceRepositoryInterface
{
    public function find(string $id): ?BillingPrice;

    public function activeFor(PlanCode $plan, BillingInterval $interval, bool $founder): ?BillingPrice;

    public function findByGatewayProduct(string $productId): ?BillingPrice;

    public function activeWithoutGatewayProduct(): Collection;

    public function linkGatewayProduct(BillingPrice $price, string $productId): BillingPrice;
}
