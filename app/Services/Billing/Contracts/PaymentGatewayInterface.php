<?php

declare(strict_types=1);

namespace App\Services\Billing\Contracts;

use App\DTOs\Billing\GatewayCheckout;
use App\DTOs\Billing\GatewayCustomerData;
use App\DTOs\Billing\GatewayProduct;
use App\DTOs\Billing\GatewayProductData;
use App\DTOs\Billing\GatewaySubscription;
use App\DTOs\Billing\GatewaySubscriptionCheckout;
use App\DTOs\Billing\OneTimeCheckoutData;
use App\DTOs\Billing\PaidSubscriptionCheckouts;
use App\DTOs\Billing\SubscriptionCheckoutData;
use Carbon\CarbonInterface;

interface PaymentGatewayInterface
{
    public function findProduct(string $externalId): ?GatewayProduct;

    public function createProduct(GatewayProductData $product): GatewayProduct;

    public function customerId(GatewayCustomerData $customer): string;

    public function createSubscriptionCheckout(SubscriptionCheckoutData $checkout): GatewayCheckout;

    public function deleteSubscriptionCheckout(string $checkoutId): void;

    public function subscriptionCheckout(string $checkoutId): GatewaySubscriptionCheckout;

    public function subscriptionsOfCheckout(string $checkoutId): array;

    public function paidSubscriptionCheckouts(string $customerId, CarbonInterface $since): PaidSubscriptionCheckouts;

    public function subscription(string $subscriptionId): ?GatewaySubscription;

    public function cancelSubscription(string $subscriptionId): void;

    public function createOneTimeCheckout(OneTimeCheckoutData $checkout): GatewayCheckout;

    public function oneTimeCheckout(string $checkoutId): GatewaySubscriptionCheckout;

    public function changeSubscriptionPlan(string $subscriptionId, string $productId): string;
}
