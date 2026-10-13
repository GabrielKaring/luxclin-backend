<?php

declare(strict_types=1);

namespace App\Services\Billing;

use App\DTOs\Billing\PlanChangeResult;
use App\Enums\BillingInterval;
use App\Enums\ClinicAccessStatus;
use App\Enums\PlanChangeKind;
use App\Enums\PlanCode;
use App\Enums\PlanModule;
use App\Enums\SubscriptionSource;
use App\Exceptions\PaymentGatewayUnavailableException;
use App\Exceptions\ResourceConflictException;
use App\Jobs\RequestGatewayPlanChange;
use App\Models\Clinic;
use App\Models\ClinicSubscription;
use App\Models\User;
use App\Repositories\Contracts\BillingAuditRepositoryInterface;
use App\Repositories\Contracts\ClinicRepositoryInterface;
use App\Repositories\Contracts\ClinicSubscriptionRepositoryInterface;
use App\Services\Clinic\ClinicAccessService;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class PlanChangeService
{
    private const SECONDS_PER_DAY = 86400;

    public function __construct(
        private readonly ClinicRepositoryInterface $clinics,
        private readonly ClinicSubscriptionRepositoryInterface $subscriptions,
        private readonly BillingAuditRepositoryInterface $audit,
        private readonly BillingCatalogService $catalog,
        private readonly CheckoutService $checkouts,
        private readonly ClinicAccessService $access,
        private readonly GatewayPlanChangeService $gatewayPlanChanges,
    ) {}

    // Sob o mesmo lock do checkout: a cobrança avulsa e o checkout anual ocupam o único pendente da clínica.
    public function change(User $owner, PlanCode $plan, BillingInterval $interval): PlanChangeResult
    {
        $clinicId = $owner->clinic_id ?? throw new ModelNotFoundException;

        return $this->checkouts->underClinicLock($clinicId, function () use ($clinicId, $owner, $plan, $interval): PlanChangeResult {
            $clinic = $this->clinics->find($clinicId) ?? throw new ModelNotFoundException;
            $subscription = $this->changeableSubscription($clinic);

            return match ($this->kindOf($subscription, $plan, $interval)) {
                PlanChangeKind::Upgrade => $this->upgrade($clinic, $subscription, $plan),
                PlanChangeKind::IntervalSwitch => new PlanChangeResult($this->checkouts->openIntervalSwitch($clinic, $owner->email, $plan)),
                PlanChangeKind::UndoScheduledChange => $this->undoScheduledChange($clinic, $subscription),
                PlanChangeKind::Downgrade => throw new ResourceConflictException('A troca para um plano menor ainda não está disponível.'),
                PlanChangeKind::AnnualToMonthly => throw ValidationException::withMessages(['interval' => [
                    'O plano anual não troca para o mensal. Cancele a assinatura, que segue valendo até o fim do período pago, e assine o mensal depois.',
                ]]),
                PlanChangeKind::Unchanged => throw ValidationException::withMessages(['plan' => ['A clínica já está neste plano e ciclo.']]),
            };
        });
    }

    // Só a assinatura paga pelo gateway, em dia e sem cancelamento troca de plano: as outras situações
    // passam pelo checkout (assinar, reativar ou regularizar).
    private function changeableSubscription(Clinic $clinic): ClinicSubscription
    {
        $subscription = $this->access->subscriptionOf($clinic);

        if ($subscription?->source !== SubscriptionSource::Gateway
            || $subscription->gateway_subscription_id === null
            || $subscription->interval === null
            || $subscription->current_period_end === null) {
            throw new ResourceConflictException('A clínica não tem assinatura paga para trocar de plano. Para assinar, use o checkout.');
        }

        if ($subscription->canceled_at !== null) {
            throw new ResourceConflictException('A assinatura está cancelada. Para voltar a assinar, use o checkout.');
        }

        if ($this->access->statusAt($clinic, $subscription, now()) !== ClinicAccessStatus::Active) {
            throw new ResourceConflictException('A assinatura está em atraso. Regularize pelo checkout antes de trocar de plano.');
        }

        return $subscription;
    }

    private function kindOf(ClinicSubscription $subscription, PlanCode $plan, BillingInterval $interval): PlanChangeKind
    {
        if ($subscription->interval === BillingInterval::Annual && $interval === BillingInterval::Monthly) {
            return PlanChangeKind::AnnualToMonthly;
        }

        if ($subscription->plan->isAbove($plan)) {
            return PlanChangeKind::Downgrade;
        }

        if ($subscription->interval !== $interval) {
            return PlanChangeKind::IntervalSwitch;
        }

        if ($subscription->plan === $plan) {
            return $subscription->scheduled_plan === null ? PlanChangeKind::Unchanged : PlanChangeKind::UndoScheduledChange;
        }

        return PlanChangeKind::Upgrade;
    }

    private function upgrade(Clinic $clinic, ClinicSubscription $subscription, PlanCode $plan): PlanChangeResult
    {
        if ($subscription->scheduled_plan !== null) {
            return $this->alreadyScheduled($subscription, $plan);
        }

        // Uma segunda troca no gateway antes da renovação acumularia outra pendente lá, sem saber qual vale.
        if ($subscription->gateway_plan_change_price_id !== null) {
            throw new ResourceConflictException('A assinatura já tem um upgrade pago que entra na cobrança da próxima renovação. Peça outra troca depois dela.');
        }

        // Com a cobrança da renovação vencida e ainda não processada (o gateway retenta ou o aviso atrasou),
        // a troca pedida agora faria a renovação que o gateway cobra pelo preço antigo ser recusada.
        if ($this->gatewayPlanChanges->chargeOverdue($subscription, now())) {
            throw new ResourceConflictException('A cobrança da renovação ainda não foi confirmada pelo gateway. Peça a troca de plano depois que ela for confirmada.');
        }

        $target = $this->catalog->priceFor($clinic, $plan, $subscription->interval);

        if ($target->gateway_product_id === null) {
            throw PaymentGatewayUnavailableException::productNotSynced($target->external_id);
        }

        $amount = $this->prorated($subscription, $target->amount_cents, now());

        if ($amount < (int) config('billing.min_proration_cents')) {
            return $this->scheduleAtRenewal($clinic, $subscription, $target->id, $plan);
        }

        return new PlanChangeResult($this->checkouts->openUpgradeCharge($clinic, $subscription, $target, $amount));
    }

    // Pedir de novo o upgrade já agendado devolve o agendamento; qualquer outra troca espera ele ser desfeito.
    private function alreadyScheduled(ClinicSubscription $subscription, PlanCode $plan): PlanChangeResult
    {
        if ($subscription->scheduled_plan !== $plan || $subscription->scheduled_interval !== $subscription->interval) {
            throw new ResourceConflictException('A assinatura já tem uma troca de plano agendada. Desfaça a troca agendada antes de pedir outra.');
        }

        return new PlanChangeResult(scheduledChange: $this->scheduledChangeOf($subscription));
    }

    // A diferença entre o preço novo e o travado na assinatura, pelos dias que faltam do período, contados
    // contra os dias de um ciclo e arredondados para cima: o upgrade nunca sai mais barato que o devido.
    private function prorated(ClinicSubscription $subscription, int $targetCents, CarbonInterface $now): int
    {
        $difference = $targetCents - (int) $subscription->amount_cents;

        if ($difference <= 0) {
            return 0;
        }

        $end = $subscription->current_period_end;
        $cycleDays = max(1, (int) round($subscription->interval->before($end)->diffInSeconds($end) / self::SECONDS_PER_DAY));
        $remainingDays = intdiv(max(0, (int) $now->diffInSeconds($end, false)) + self::SECONDS_PER_DAY - 1, self::SECONDS_PER_DAY);

        return intdiv($difference * $remainingDays + $cycleDays - 1, $cycleDays);
    }

    // Abaixo do mínimo a cobrança avulsa não compensa: o plano novo vale na próxima cobrança do gateway,
    // já pelo preço dele, e o plano atual segue até lá. O pedido ao gateway espera a véspera dela.
    private function scheduleAtRenewal(Clinic $clinic, ClinicSubscription $subscription, string $targetPriceId, PlanCode $plan): PlanChangeResult
    {
        $this->checkouts->discardPendingOf($clinic->id);

        $subscription = DB::transaction(function () use ($clinic, $subscription, $targetPriceId, $plan): ClinicSubscription {
            $clinic = $this->clinics->findForUpdate($clinic->id) ?? $clinic;
            $locked = $this->subscriptions->findForUpdate($subscription->id) ?? $subscription;

            $locked = $this->subscriptions->update($locked, [
                'scheduled_plan' => $plan,
                'scheduled_interval' => $locked->interval,
                'scheduled_change_at' => $this->gatewayPlanChanges->nextChargeAt($locked, now()) ?? $locked->current_period_end,
                'gateway_plan_change_price_id' => $targetPriceId,
            ]);

            $this->audit->recordPlanChangeScheduled($clinic, $locked);
            RequestGatewayPlanChange::dispatch($locked->id)->afterCommit();

            return $locked;
        });

        return new PlanChangeResult(
            scheduledChange: $this->scheduledChangeOf($subscription),
            lostModules: $this->lostModules($subscription->plan, $plan),
        );
    }

    // Só desfaz o que ainda não chegou ao gateway: lá a troca pedida não tem como ser retirada, e pedir a
    // volta deixaria duas trocas pendentes sem saber qual vale na renovação.
    private function undoScheduledChange(Clinic $clinic, ClinicSubscription $subscription): PlanChangeResult
    {
        DB::transaction(function () use ($clinic, $subscription): void {
            $clinic = $this->clinics->findForUpdate($clinic->id) ?? $clinic;
            $locked = $this->subscriptions->findForUpdate($subscription->id) ?? $subscription;

            if ($locked->scheduled_plan === null) {
                return;
            }

            if ($locked->gateway_plan_change_id !== null) {
                throw new ResourceConflictException('A troca agendada já foi registrada na cobrança da renovação, que está próxima: ela não pode ser desfeita agora.');
            }

            $undone = $locked->scheduled_plan;

            $locked = $this->subscriptions->update($locked, [
                'scheduled_plan' => null,
                'scheduled_interval' => null,
                'scheduled_change_at' => null,
                'gateway_plan_change_price_id' => null,
            ]);

            $this->audit->recordScheduledPlanChangeUndone($clinic, $locked, $undone);
        });

        return new PlanChangeResult;
    }

    private function scheduledChangeOf(ClinicSubscription $subscription): ScheduledPlanChange
    {
        return new ScheduledPlanChange($subscription->scheduled_plan, $subscription->scheduled_interval, $subscription->scheduled_change_at);
    }

    private function lostModules(PlanCode $from, PlanCode $to): array
    {
        return array_values(array_filter(
            $from->modules(),
            fn (PlanModule $module): bool => ! in_array($module, $to->modules(), true),
        ));
    }
}
