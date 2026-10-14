<?php

declare(strict_types=1);

namespace App\Services\Billing;

use App\DTOs\Billing\BillingSubscriptionOverview;
use App\Enums\SubscriptionSource;
use App\Models\User;
use App\Repositories\Contracts\BillingCheckoutRepositoryInterface;
use App\Repositories\Contracts\BillingPaymentRepositoryInterface;
use App\Repositories\Contracts\ClinicRepositoryInterface;
use App\Repositories\Contracts\ClinicSubscriptionRepositoryInterface;
use App\Services\Clinic\ClinicAccessService;
use App\Support\Cnpj;
use Illuminate\Database\Eloquent\ModelNotFoundException;

class BillingSubscriptionService
{
    public function __construct(
        private readonly ClinicRepositoryInterface $clinics,
        private readonly ClinicSubscriptionRepositoryInterface $subscriptions,
        private readonly BillingCheckoutRepositoryInterface $checkouts,
        private readonly BillingPaymentRepositoryInterface $payments,
        private readonly ClinicAccessService $access,
        private readonly EntitlementService $entitlements,
    ) {}

    public function overviewOf(User $owner): ?BillingSubscriptionOverview
    {
        $clinic = $this->clinics->find($owner->clinic_id) ?? throw new ModelNotFoundException;
        $subscription = $this->access->subscriptionOf($clinic);
        $pending = $this->checkouts->pendingFor($clinic->id);

        if ($subscription === null && $pending === null) {
            return null;
        }

        $plan = $this->entitlements->planOf($clinic);
        $access = $this->access->accessWith($clinic, $subscription);

        return new BillingSubscriptionOverview(
            $plan->code,
            $plan->interval,
            $access->status,
            $access->currentPeriodEnd,
            $subscription !== null && $this->access->canceledWithinPeriod($subscription),
            $plan->scheduledChange,
            $pending,
            $this->payments->latestForClinic($clinic->id),
        );
    }

    // O cliente do gateway é o CNPJ: trocá-lo com a assinatura viva desencontraria a cobrança da
    // clínica. Reinformar o mesmo CNPJ não é troca.
    public function blocksDocumentChange(string $clinicId, string $document): bool
    {
        $clinic = $this->clinics->find($clinicId);

        return $clinic !== null
            && $clinic->document !== Cnpj::normalize($document)
            && $this->subscriptions->currentFor($clinicId)?->source === SubscriptionSource::Gateway;
    }
}
