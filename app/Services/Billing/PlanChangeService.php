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
use App\Models\BillingPrice;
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

    private const CHARGED_DOWNGRADE = 'A troca de plano agendada já foi cobrada na renovação e vale a partir do fim do período pago. Peça outra troca depois que ela valer.';

    public function __construct(
        private readonly ClinicRepositoryInterface $clinics,
        private readonly ClinicSubscriptionRepositoryInterface $subscriptions,
        private readonly BillingAuditRepositoryInterface $audit,
        private readonly BillingCatalogService $catalog,
        private readonly CheckoutService $checkouts,
        private readonly ClinicAccessService $access,
        private readonly EntitlementService $entitlements,
        private readonly GatewayPlanChangeService $gatewayPlanChanges,
        private readonly ScheduledPlanChangeService $scheduledChanges,
    ) {}

    // Sob o mesmo lock do checkout: a cobrança avulsa e o checkout anual ocupam o único pendente da clínica.
    public function change(User $owner, PlanCode $plan, BillingInterval $interval): PlanChangeResult
    {
        $clinicId = $owner->clinic_id ?? throw new ModelNotFoundException;

        return $this->checkouts->underClinicLock($clinicId, function () use ($clinicId, $owner, $plan, $interval): PlanChangeResult {
            [$clinic, $subscription] = $this->settledSubscription($clinicId);

            return match ($this->kindOf($subscription, $plan, $interval)) {
                PlanChangeKind::Upgrade => $this->upgrade($clinic, $subscription, $plan),
                PlanChangeKind::IntervalSwitch => $this->switchInterval($clinic, $subscription, $owner, $plan),
                PlanChangeKind::UndoScheduledChange => $this->undoScheduledChange($clinic, $subscription),
                PlanChangeKind::Downgrade => $this->downgrade($clinic, $subscription, $plan, $interval),
                PlanChangeKind::AnnualToMonthly => throw ValidationException::withMessages(['interval' => [
                    'O plano anual não troca para o mensal. Cancele a assinatura, que segue valendo até o fim do período pago, e assine o mensal depois.',
                ]]),
                PlanChangeKind::Unchanged => throw ValidationException::withMessages(['plan' => ['A clínica já está neste plano e ciclo.']]),
            };
        });
    }

    public function undoScheduled(User $owner): void
    {
        $clinicId = $owner->clinic_id ?? throw new ModelNotFoundException;

        $this->checkouts->underClinicLock($clinicId, function () use ($clinicId): void {
            [$clinic, $subscription] = $this->settledSubscription($clinicId);

            if ($subscription->scheduled_plan === null) {
                throw new ResourceConflictException('A assinatura não tem troca de plano agendada.');
            }

            $this->undoScheduledChange($clinic, $subscription);
        });
    }

    // A troca decide sobre o plano que a clínica vê: o menor já cobrado que passou do fim do período é
    // gravado antes, como na rotina, para o pedido não ser julgado pelo plano maior que já não vale.
    private function settledSubscription(string $clinicId): array
    {
        $clinic = $this->clinics->find($clinicId) ?? throw new ModelNotFoundException;
        $subscription = $this->changeableSubscription($clinic);
        $applied = $this->scheduledChanges->applyDue($clinic, $subscription);

        if ($applied === null) {
            return [$clinic, $subscription];
        }

        return [$this->clinics->find($clinicId) ?? $clinic, $applied];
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
        $scheduled = $this->pendingChangeOf($subscription, $plan);

        if ($scheduled !== null) {
            return $scheduled;
        }

        $target = $this->targetPrice($clinic, $plan, $subscription->interval);
        $amount = $this->prorated($subscription, $target->amount_cents, now());

        if ($amount < (int) config('billing.min_proration_cents')) {
            return $this->schedule($clinic, $subscription, $target->id, $plan);
        }

        return new PlanChangeResult($this->checkouts->openUpgradeCharge($clinic, $subscription, $target, $amount));
    }

    // Com o plano menor já cobrado à espera do fim do período, o anual misturaria os dois planos nos dias
    // creditados: a troca de ciclo espera o plano menor valer, como qualquer outra troca.
    private function switchInterval(Clinic $clinic, ClinicSubscription $subscription, User $owner, PlanCode $plan): PlanChangeResult
    {
        if ($this->entitlements->awaitsPeriodEnd($subscription)) {
            throw new ResourceConflictException(self::CHARGED_DOWNGRADE);
        }

        return new PlanChangeResult($this->checkouts->openIntervalSwitch($clinic, $owner->email, $plan));
    }

    // O plano menor vale no fim do período pago, sem cobrança agora. O ciclo fica: a troca registrada no
    // gateway mudaria a cadência das cobranças dele, que o Luxclin acompanha pela âncora da assinatura.
    private function downgrade(Clinic $clinic, ClinicSubscription $subscription, PlanCode $plan, BillingInterval $interval): PlanChangeResult
    {
        if ($interval !== $subscription->interval) {
            throw ValidationException::withMessages(['interval' => [
                'A troca para um plano menor mantém o ciclo da assinatura. Peça o plano menor no ciclo atual e troque o ciclo depois.',
            ]]);
        }

        return $this->pendingChangeOf($subscription, $plan)
            ?? $this->schedule($clinic, $subscription, $this->targetPrice($clinic, $plan, $subscription->interval)->id, $plan);
    }

    private function pendingChangeOf(ClinicSubscription $subscription, PlanCode $plan): ?PlanChangeResult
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

        return null;
    }

    private function targetPrice(Clinic $clinic, PlanCode $plan, BillingInterval $interval): BillingPrice
    {
        $target = $this->catalog->priceFor($clinic, $plan, $interval);

        if ($target->gateway_product_id === null) {
            throw PaymentGatewayUnavailableException::productNotSynced($target->external_id);
        }

        return $target;
    }

    // Pedir de novo a troca já agendada devolve o agendamento; qualquer outra troca espera ele ser desfeito.
    private function alreadyScheduled(ClinicSubscription $subscription, PlanCode $plan): PlanChangeResult
    {
        if ($subscription->scheduled_plan !== $plan || $subscription->scheduled_interval !== $subscription->interval) {
            throw new ResourceConflictException($this->entitlements->awaitsPeriodEnd($subscription)
                ? self::CHARGED_DOWNGRADE
                : 'A assinatura já tem uma troca de plano agendada. Desfaça a troca agendada antes de pedir outra.');
        }

        return new PlanChangeResult(
            scheduledChange: $this->scheduledChangeOf($subscription),
            lostModules: $this->lostModules($subscription->plan, $plan),
        );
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

    // O upgrade abaixo do mínimo vale na próxima cobrança do gateway, já pelo preço dele; o downgrade, no
    // fim do período pago. O pedido ao gateway espera a véspera da cobrança, e até lá a troca se desfaz.
    private function schedule(Clinic $clinic, ClinicSubscription $subscription, string $targetPriceId, PlanCode $plan): PlanChangeResult
    {
        $this->checkouts->discardPendingOf($clinic->id);

        $subscription = DB::transaction(function () use ($clinic, $subscription, $targetPriceId, $plan): ClinicSubscription {
            $clinic = $this->clinics->findForUpdate($clinic->id) ?? $clinic;
            $locked = $this->subscriptions->findForUpdate($subscription->id) ?? $subscription;

            $locked = $this->subscriptions->update($locked, [
                'scheduled_plan' => $plan,
                'scheduled_interval' => $locked->interval,
                'scheduled_change_at' => $this->scheduledChanges->effectiveAt($locked, $plan, now()),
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

            if ($this->entitlements->awaitsPeriodEnd($locked)) {
                throw new ResourceConflictException('A troca agendada já foi cobrada na renovação e vale a partir do fim do período pago: ela não pode ser desfeita.');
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
