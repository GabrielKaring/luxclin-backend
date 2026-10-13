<?php

declare(strict_types=1);

namespace App\Services\Billing;

use App\DTOs\Billing\GatewayCustomerData;
use App\DTOs\Billing\GatewayProductData;
use App\DTOs\Billing\OneTimeCheckoutData;
use App\DTOs\Billing\SubscriptionCheckoutData;
use App\Enums\BillingInterval;
use App\Enums\CheckoutPurpose;
use App\Enums\CheckoutStatus;
use App\Enums\ClinicAccessStatus;
use App\Enums\PlanCode;
use App\Enums\SubscriptionSource;
use App\Exceptions\PaymentGatewayUnavailableException;
use App\Exceptions\ResourceConflictException;
use App\Models\BillingCheckout;
use App\Models\BillingPrice;
use App\Models\Clinic;
use App\Models\ClinicSubscription;
use App\Models\User;
use App\Repositories\Contracts\BillingCheckoutRepositoryInterface;
use App\Repositories\Contracts\ClinicRepositoryInterface;
use App\Services\Billing\Contracts\PaymentGatewayInterface;
use App\Services\Clinic\ClinicAccessService;
use App\Services\Clinic\ClinicTrialService;
use Carbon\CarbonInterface;
use Closure;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class CheckoutService
{
    private const LOCK_PREFIX = 'billing-checkout:';

    private const LOCK_SECONDS = 120;

    private const LOCK_WAIT_SECONDS = 15;

    public function __construct(
        private readonly ClinicRepositoryInterface $clinics,
        private readonly BillingCheckoutRepositoryInterface $checkouts,
        private readonly BillingCatalogService $catalog,
        private readonly ClinicAccessService $access,
        private readonly ClinicTrialService $trials,
        private readonly PaymentGatewayInterface $gateway,
        private readonly SubscriptionSynchronizer $synchronizer,
    ) {}

    public function start(User $owner, PlanCode $plan, BillingInterval $interval): BillingCheckout
    {
        $clinic = $this->clinics->find($owner->clinic_id) ?? throw new ModelNotFoundException;

        return $this->underClinicLock(
            $clinic->id,
            fn (): BillingCheckout => $this->open(
                $clinic,
                $owner->email,
                $plan,
                $interval,
                $this->purposeFor($clinic, $this->access->subscriptionOf($clinic)),
            ),
        );
    }

    // Quem chama segura o lock da clínica.
    public function openIntervalSwitch(Clinic $clinic, string $ownerEmail, PlanCode $plan): BillingCheckout
    {
        return $this->open($clinic, $ownerEmail, $plan, BillingInterval::Annual, CheckoutPurpose::IntervalSwitch);
    }

    // Quem chama segura o lock da clínica. O produto é criado por cobrança: o gateway não tem preço
    // avulso sem produto, e o valor muda a cada dia do período.
    public function openUpgradeCharge(Clinic $clinic, ClinicSubscription $subscription, BillingPrice $target, int $amountCents): BillingCheckout
    {
        $pending = $this->checkouts->pendingFor($clinic->id);

        if ($pending !== null
            && $pending->purpose === CheckoutPurpose::UpgradeCharge
            && $pending->billing_price_id === $target->id
            && $pending->clinic_subscription_id === $subscription->id
            && $pending->amount_cents === $amountCents
            && $pending->subscription_period_end?->equalTo($subscription->current_period_end) === true) {
            return $pending;
        }

        $this->release($pending);
        $customerId = (string) $subscription->gateway_customer_id;

        $product = $this->gateway->createProduct(new GatewayProductData(
            'luxclin-upgrade-'.Str::uuid(),
            "Luxclin upgrade para {$target->plan->label()} {$target->interval->label()} (diferença do período)",
            $amountCents,
            null,
        ));

        $checkout = $this->gateway->createOneTimeCheckout(new OneTimeCheckoutData(
            $product->id,
            $amountCents,
            $customerId,
            $this->returnUrl(),
            ['clinic_id' => $clinic->id, 'purpose' => CheckoutPurpose::UpgradeCharge->value],
        ));

        return $this->checkouts->create([
            'clinic_id' => $clinic->id,
            'billing_price_id' => $target->id,
            'plan' => $target->plan,
            'interval' => $target->interval,
            'purpose' => CheckoutPurpose::UpgradeCharge,
            'status' => CheckoutStatus::Pending,
            'amount_cents' => $amountCents,
            'gateway_checkout_id' => $checkout->id,
            'gateway_customer_id' => $customerId,
            'url' => $checkout->url,
            'clinic_subscription_id' => $subscription->id,
            'gateway_product_id' => $product->id,
            'subscription_period_end' => $subscription->current_period_end,
        ]);
    }

    // Quem chama segura o lock da clínica.
    public function discardPendingOf(string $clinicId): void
    {
        $this->release($this->checkouts->pendingFor($clinicId));
    }

    public function underClinicLock(string $clinicId, Closure $callback): mixed
    {
        try {
            return Cache::lock(self::LOCK_PREFIX.$clinicId, self::LOCK_SECONDS)->block(self::LOCK_WAIT_SECONDS, $callback);
        } catch (LockTimeoutException) {
            throw PaymentGatewayUnavailableException::checkoutInProgress($clinicId);
        }
    }

    // O mesmo caminho do webhook: o pendente só vira assinatura com o pagamento confirmado no gateway.
    public function verify(User $owner): void
    {
        $clinic = $this->clinics->find($owner->clinic_id) ?? throw new ModelNotFoundException;
        $pending = $this->checkouts->pendingFor($clinic->id);

        if ($pending === null) {
            return;
        }

        try {
            $this->synchronizer->sync($pending->gateway_checkout_id);
        } catch (PaymentGatewayUnavailableException $e) {
            if (! $e->awaitingConfirmation) {
                throw $e;
            }
        }
    }

    public function discardPendingOfPurgeable(string $clinicId, CarbonInterface $now): bool
    {
        return $this->underClinicLock($clinicId, function () use ($clinicId, $now): bool {
            $clinic = $this->clinics->find($clinicId);
            $pending = $this->checkouts->pendingFor($clinicId);

            if ($clinic === null || $pending === null || ! $this->trials->awaitsPurge($clinic, $now)) {
                return false;
            }

            return $this->discard($pending);
        });
    }

    private function open(Clinic $clinic, string $ownerEmail, PlanCode $plan, BillingInterval $interval, CheckoutPurpose $purpose): BillingCheckout
    {
        if ($clinic->document === null) {
            throw ValidationException::withMessages(['document' => ['Informe o CNPJ da clínica antes de assinar.']]);
        }

        $price = $this->catalog->priceFor($clinic, $plan, $interval);
        $productId = $price->gateway_product_id ?? throw PaymentGatewayUnavailableException::productNotSynced($price->external_id);
        $pending = $this->checkouts->pendingFor($clinic->id);

        if ($pending !== null && $pending->billing_price_id === $price->id && $pending->purpose === $purpose) {
            return $pending;
        }

        $this->release($pending);

        $customerId = $this->gateway->customerId(new GatewayCustomerData(
            $ownerEmail,
            $clinic->document,
            $clinic->legal_name ?: $clinic->name,
        ));

        $checkout = $this->gateway->createSubscriptionCheckout(new SubscriptionCheckoutData(
            $productId,
            $price->amount_cents,
            $customerId,
            $this->returnUrl(),
            (int) config('billing.checkout.retry_attempts'),
            (int) config('billing.checkout.retry_every_days'),
            ['clinic_id' => $clinic->id, 'purpose' => $purpose->value],
        ));

        return $this->checkouts->create([
            'clinic_id' => $clinic->id,
            'billing_price_id' => $price->id,
            'plan' => $price->plan,
            'interval' => $price->interval,
            'purpose' => $purpose,
            'status' => CheckoutStatus::Pending,
            'amount_cents' => $price->amount_cents,
            'gateway_checkout_id' => $checkout->id,
            'gateway_customer_id' => $customerId,
            'url' => $checkout->url,
        ]);
    }

    // Em atraso, a assinatura viva no gateway ainda tenta cobrar: o checkout novo a substitui, e ela
    // só é cancelada depois que o novo for pago.
    private function purposeFor(Clinic $clinic, ?ClinicSubscription $subscription): CheckoutPurpose
    {
        if ($subscription?->source !== SubscriptionSource::Gateway) {
            return CheckoutPurpose::New;
        }

        if ($subscription->canceled_at !== null) {
            return CheckoutPurpose::Reactivation;
        }

        return match ($this->access->statusAt($clinic, $subscription, now())) {
            ClinicAccessStatus::PastDue, ClinicAccessStatus::Suspended, ClinicAccessStatus::Blocked => CheckoutPurpose::Regularization,
            ClinicAccessStatus::Trial,
            ClinicAccessStatus::TrialExpired,
            ClinicAccessStatus::Active,
            ClinicAccessStatus::Canceled => throw new ResourceConflictException('A clínica já tem uma assinatura ativa. Para mudar de plano ou de ciclo, use a troca de plano.'),
        };
    }

    private function release(?BillingCheckout $pending): void
    {
        if ($pending !== null
            && ! $this->discard($pending)
            && $this->checkouts->findByGatewayId($pending->gateway_checkout_id)?->status !== CheckoutStatus::Rejected) {
            throw new ResourceConflictException('O checkout aberto acabou de ser concluído no gateway. Confira a assinatura antes de abrir outro.');
        }
    }

    // A cobrança avulsa só é descartada aqui: apagá-la no gateway não foi validado. Paga depois, ela não
    // aplica nada e o operador é avisado para reembolsar.
    private function discard(BillingCheckout $checkout): bool
    {
        return DB::transaction(function () use ($checkout): bool {
            if (! $this->checkouts->discard($checkout, now())) {
                return false;
            }

            if (! $checkout->purpose->chargesOnce()) {
                $this->gateway->deleteSubscriptionCheckout($checkout->gateway_checkout_id);
            }

            return true;
        });
    }

    private function returnUrl(): string
    {
        return rtrim((string) config('app.frontend_url'), '/').config('billing.checkout.return_path');
    }
}
