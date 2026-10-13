<?php

declare(strict_types=1);

namespace App\Repositories\Eloquent;

use App\Models\BillingPayment;
use App\Repositories\Contracts\BillingPaymentRepositoryInterface;
use Illuminate\Support\Collection;

class BillingPaymentRepository implements BillingPaymentRepositoryInterface
{
    public function create(array $data): BillingPayment
    {
        return BillingPayment::query()->create($data);
    }

    public function existsForClinic(string $clinicId): bool
    {
        return BillingPayment::query()
            ->withoutGlobalScope('tenant')
            ->where('clinic_id', $clinicId)
            ->exists();
    }

    public function latestForClinic(string $clinicId): Collection
    {
        return BillingPayment::query()
            ->where('clinic_id', $clinicId)
            ->orderByDesc('paid_at')
            ->orderByDesc('id')
            ->get();
    }

    // Só preenche: o id gravado não é trocado por outro evento.
    public function attachGatewayPaymentId(string $gatewayCheckoutId, string $gatewayPaymentId): void
    {
        BillingPayment::query()
            ->withoutGlobalScope('tenant')
            ->where('gateway_checkout_id', $gatewayCheckoutId)
            ->whereNull('gateway_payment_id')
            ->update(['gateway_payment_id' => $gatewayPaymentId]);
    }
}
