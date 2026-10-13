<?php

declare(strict_types=1);

namespace App\Services\Billing\Contracts;

use App\DTOs\Billing\GatewayCheckout;
use App\DTOs\Billing\GatewayCustomerData;
use App\DTOs\Billing\GatewayProduct;
use App\DTOs\Billing\GatewayProductData;
use App\DTOs\Billing\GatewaySubscriptionCheckout;
use App\DTOs\Billing\SubscriptionCheckoutData;

interface PaymentGatewayInterface
{
    public function findProduct(string $externalId): ?GatewayProduct;

    public function createProduct(GatewayProductData $product): GatewayProduct;

    public function customerId(GatewayCustomerData $customer): string;

    public function createSubscriptionCheckout(SubscriptionCheckoutData $checkout): GatewayCheckout;

    public function deleteSubscriptionCheckout(string $checkoutId): void;

    public function subscriptionCheckout(string $checkoutId): GatewaySubscriptionCheckout;

    public function subscriptionsOfCheckout(string $checkoutId): array;

    public function cancelSubscription(string $subscriptionId): void;
}
