<?php

declare(strict_types=1);

namespace App\Services\Billing;

use App\DTOs\Billing\CatalogSyncEntry;
use App\DTOs\Billing\GatewayProduct;
use App\DTOs\Billing\GatewayProductData;
use App\DTOs\Billing\SellablePlan;
use App\Enums\BillingInterval;
use App\Enums\CatalogSyncOutcome;
use App\Enums\PlanCode;
use App\Exceptions\PaymentGatewayUnavailableException;
use App\Models\BillingPrice;
use App\Models\Clinic;
use App\Models\User;
use App\Repositories\Contracts\BillingPriceRepositoryInterface;
use App\Repositories\Contracts\ClinicRepositoryInterface;
use App\Services\Billing\Contracts\PaymentGatewayInterface;
use App\Services\Clinic\ClinicAccessService;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\Log;

class BillingCatalogService
{
    public function __construct(
        private readonly ClinicRepositoryInterface $clinics,
        private readonly BillingPriceRepositoryInterface $prices,
        private readonly PaymentGatewayInterface $gateway,
        private readonly EntitlementService $entitlements,
        private readonly ClinicAccessService $access,
    ) {}

    public function plansFor(User $owner): array
    {
        $clinic = $this->clinics->find($owner->clinic_id) ?? throw new ModelNotFoundException;
        $founder = $this->usesFounderPricing($clinic);
        $recommended = $this->entitlements->planOf($clinic)->recommended;

        return array_map(fn (PlanCode $plan): SellablePlan => new SellablePlan(
            $plan,
            $plan === $recommended,
            array_values(array_filter(array_map(
                fn (BillingInterval $interval): ?BillingPrice => $this->activePrice($plan, $interval, $founder),
                BillingInterval::cases(),
            ))),
        ), PlanCode::sellable());
    }

    public function priceFor(Clinic $clinic, PlanCode $plan, BillingInterval $interval): BillingPrice
    {
        return $this->activePriceFor($clinic, $plan, $interval)
            ?? throw PaymentGatewayUnavailableException::priceMissing($plan->value, $interval->value);
    }

    public function activePriceFor(Clinic $clinic, PlanCode $plan, BillingInterval $interval): ?BillingPrice
    {
        return $this->activePrice($plan, $interval, $this->usesFounderPricing($clinic));
    }

    public function syncWithGateway(): array
    {
        return $this->prices->activeWithoutGatewayProduct()
            ->map(fn (BillingPrice $price): CatalogSyncEntry => new CatalogSyncEntry($price->external_id, $this->sync($price)))
            ->all();
    }

    private function usesFounderPricing(Clinic $clinic): bool
    {
        return $clinic->founder_pricing === true
            && ! $this->access->accessOf($clinic)->status->losesFounderPricing();
    }

    private function activePrice(PlanCode $plan, BillingInterval $interval, bool $founder): ?BillingPrice
    {
        return ($founder ? $this->prices->activeFor($plan, $interval, true) : null)
            ?? $this->prices->activeFor($plan, $interval, false);
    }

    private function sync(BillingPrice $price): CatalogSyncOutcome
    {
        try {
            $existing = $this->gateway->findProduct($price->external_id);

            if ($existing !== null && ! $this->matches($existing, $price)) {
                return CatalogSyncOutcome::Conflict;
            }

            $product = $existing ?? $this->gateway->createProduct(new GatewayProductData(
                $price->external_id,
                $this->productName($price),
                $price->amount_cents,
                $price->interval,
            ));
        } catch (PaymentGatewayUnavailableException $e) {
            Log::error('O catálogo não foi sincronizado com o gateway de pagamento.', [
                'external_id' => $price->external_id,
                ...$e->context(),
            ]);

            return CatalogSyncOutcome::Failed;
        }

        $this->prices->linkGatewayProduct($price, $product->id);

        return $existing === null ? CatalogSyncOutcome::Created : CatalogSyncOutcome::Linked;
    }

    private function matches(GatewayProduct $product, BillingPrice $price): bool
    {
        return $product->amountCents === $price->amount_cents && $product->interval === $price->interval;
    }

    private function productName(BillingPrice $price): string
    {
        $name = "Luxclin {$price->plan->label()} {$price->interval->label()}";

        return $price->founder ? "{$name} (fundadora)" : $name;
    }
}
