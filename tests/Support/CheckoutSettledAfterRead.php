<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Models\BillingCheckout;
use App\Repositories\Contracts\BillingCheckoutRepositoryInterface;
use App\Repositories\Eloquent\BillingCheckoutRepository;

final class CheckoutSettledAfterRead extends BillingCheckoutRepository
{
    public function __construct(private readonly array $settledAs) {}

    public static function bind(array $settledAs): void
    {
        app()->bind(BillingCheckoutRepositoryInterface::class, fn (): self => new self($settledAs));
    }

    public function pendingFor(string $clinicId): ?BillingCheckout
    {
        $pending = parent::pendingFor($clinicId);

        if ($pending !== null) {
            BillingCheckout::query()->withoutGlobalScopes()->whereKey($pending->id)->update($this->settledAs);
        }

        return $pending;
    }
}
