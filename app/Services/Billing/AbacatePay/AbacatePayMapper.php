<?php

declare(strict_types=1);

namespace App\Services\Billing\AbacatePay;

use App\DTOs\Billing\GatewayProduct;
use App\DTOs\Billing\GatewaySubscription;
use App\DTOs\Billing\GatewaySubscriptionCheckout;
use App\Enums\BillingInterval;
use App\Enums\PaymentMethod;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

class AbacatePayMapper
{
    public const PENDING = 'PENDING';

    public const PAID = 'PAID';

    private const ACTIVE = 'ACTIVE';

    public function __construct(private readonly AbacatePayTransport $transport) {}

    public function subscription(string $route, array $data, array $checkoutIdRule): GatewaySubscription
    {
        $this->transport->ensureShape($route, $data, [
            'id' => ['required', 'string'],
            'checkoutId' => $checkoutIdRule,
            'customerId' => ['required', 'string'],
            'amount' => ['required', 'integer:strict'],
            'status' => ['required', 'string'],
            'method' => ['nullable', 'string'],
            'createdAt' => ['required', 'date'],
        ]);

        return new GatewaySubscription(
            $data['id'],
            $data['checkoutId'],
            $data['customerId'],
            $data['amount'],
            $data['status'] === self::ACTIVE,
            PaymentMethod::tryFrom(strtolower((string) ($data['method'] ?? ''))),
            CarbonImmutable::parse($data['createdAt'])->utc(),
        );
    }

    public function checkoutState(array $data): GatewaySubscriptionCheckout
    {
        return new GatewaySubscriptionCheckout(
            $data['id'],
            $data['status'] === self::PAID,
            $data['status'] === self::PENDING,
            $data['amount'],
            $data['paidAmount'],
            $data['customerId'],
            array_column($data['items'], 'id'),
            $data['receiptUrl'] ?? null,
        );
    }

    public function product(string $route, array $data, string $externalId): GatewayProduct
    {
        $this->transport->ensureShape($route, $data, [
            'id' => ['required', 'string'],
            'externalId' => ['required', Rule::in([$externalId])],
            'price' => ['required', 'integer:strict'],
            'cycle' => ['present', 'nullable', 'string'],
        ]);

        return new GatewayProduct($data['id'], $data['price'], $this->interval($data['cycle']));
    }

    public function readableDate(mixed $value): ?CarbonImmutable
    {
        if (! is_string($value) || Validator::make(['date' => $value], ['date' => ['date']])->fails()) {
            return null;
        }

        return CarbonImmutable::parse($value);
    }

    public function cycle(BillingInterval $interval): string
    {
        return match ($interval) {
            BillingInterval::Monthly => 'MONTHLY',
            BillingInterval::Annual => 'ANNUALLY',
        };
    }

    private function interval(?string $cycle): ?BillingInterval
    {
        foreach (BillingInterval::cases() as $interval) {
            if ($this->cycle($interval) === $cycle) {
                return $interval;
            }
        }

        return null;
    }
}
