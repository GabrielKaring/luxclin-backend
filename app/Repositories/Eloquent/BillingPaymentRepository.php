<?php

declare(strict_types=1);

namespace App\Repositories\Eloquent;

use App\Enums\BillingInterval;
use App\Enums\CheckoutPurpose;
use App\Enums\PaymentReversal;
use App\Enums\PlanCode;
use App\Models\BillingCheckout;
use App\Models\BillingPayment;
use App\Models\BillingPrice;
use App\Repositories\Contracts\BillingPaymentRepositoryInterface;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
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

    public function findByGatewayCheckoutId(string $gatewayCheckoutId): ?BillingPayment
    {
        return $this->unscoped()->where('gateway_checkout_id', $gatewayCheckoutId)->first();
    }

    public function existsForGatewayPayment(string $gatewayPaymentId): bool
    {
        return $this->unscoped()->where('gateway_payment_id', $gatewayPaymentId)->exists();
    }

    // A renovação é o único pagamento sem checkout do Luxclin: o da contratação e o da diferença têm o deles.
    public function countRenewalsOfSubscription(string $clinicSubscriptionId): int
    {
        return $this->unscoped()
            ->where('clinic_subscription_id', $clinicSubscriptionId)
            ->whereNull('billing_checkout_id')
            ->count();
    }

    // A diferença do upgrade não é cobrança do período: fica de fora.
    public function latestOfSubscriptionForUpdate(string $clinicSubscriptionId): ?BillingPayment
    {
        return $this->periodPaymentsOf($clinicSubscriptionId)
            ->orderByDesc('paid_at')
            ->orderByDesc('id')
            ->lockForUpdate()
            ->first();
    }

    // O pagamento não guarda o preço: é do plano o que foi pago pelo valor de um preço dele no ciclo, ativo ou não.
    public function latestPeriodAmountInPlan(string $clinicSubscriptionId, PlanCode $plan, BillingInterval $interval): ?int
    {
        $amount = $this->periodPaymentsOf($clinicSubscriptionId)
            ->whereNull('reversal')
            ->whereIn('amount_cents', BillingPrice::query()
                ->select('amount_cents')
                ->where('plan', $plan)
                ->where('interval', $interval))
            ->orderByDesc('paid_at')
            ->orderByDesc('id')
            ->value('amount_cents');

        return $amount === null ? null : (int) $amount;
    }

    public function findOfClinicForUpdate(string $clinicId, string $gatewayCheckoutId): ?BillingPayment
    {
        return $this->unscoped()
            ->where('clinic_id', $clinicId)
            ->where('gateway_checkout_id', $gatewayCheckoutId)
            ->lockForUpdate()
            ->first();
    }

    public function markReversed(BillingPayment $payment, PaymentReversal $reversal, CarbonInterface $at): BillingPayment
    {
        $payment->update(['reversal' => $reversal, 'reversed_at' => $at]);

        return $payment;
    }

    private function periodPaymentsOf(string $clinicSubscriptionId): Builder
    {
        return $this->unscoped()
            ->where('clinic_subscription_id', $clinicSubscriptionId)
            ->where(fn (Builder $query): Builder => $query
                ->whereNull('billing_checkout_id')
                ->orWhereNotIn('billing_checkout_id', BillingCheckout::query()
                    ->withoutGlobalScope('tenant')
                    ->select('id')
                    ->where('purpose', CheckoutPurpose::UpgradeCharge)));
    }

    private function unscoped(): Builder
    {
        return BillingPayment::query()->withoutGlobalScope('tenant');
    }
}
