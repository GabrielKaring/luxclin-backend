<?php

declare(strict_types=1);

namespace App\Services\Billing;

use App\Enums\BillingInterval;
use App\Enums\PermissionName;
use App\Enums\PlanCode;
use App\Enums\PlanModule;
use App\Enums\PlanSource;
use App\Models\Clinic;
use App\Models\ClinicSubscription;
use App\Models\User;
use App\Repositories\Contracts\ClinicRepositoryInterface;
use App\Repositories\Contracts\ClinicSubscriptionRepositoryInterface;
use App\Repositories\Contracts\CommissionRepositoryInterface;
use App\Repositories\Contracts\UserRepositoryInterface;
use Carbon\CarbonInterface;
use Closure;

class EntitlementService
{
    private const TRIAL_PLAN = PlanCode::Profissional;

    private const UNSUBSCRIBED_PLAN = PlanCode::Essencial;

    // Módulos do plano por clínica, com o instante em que o plano menor já cobrado passa a valer: válidos
    // até ele ou até a próxima gravação da clínica ou da assinatura dela.
    private array $plannedModules = [];

    private array $trackedClinics = [];

    public function __construct(
        private readonly ClinicRepositoryInterface $clinics,
        private readonly ClinicSubscriptionRepositoryInterface $subscriptions,
        private readonly CommissionRepositoryInterface $commissions,
        private readonly UserRepositoryInterface $users,
    ) {}

    public function planOf(Clinic $clinic): EffectivePlan
    {
        return $this->resolve($clinic, $this->subscriptions->currentFor($clinic->id), withRecommendation: true);
    }

    public function modulesOf(?Clinic $clinic): array
    {
        return $this->enforcedModules($clinic?->id, fn (): ?Clinic => $clinic);
    }

    public function hasModule(?Clinic $clinic, PlanModule $module): bool
    {
        return in_array($module, $this->modulesOf($clinic), true);
    }

    public function hasModuleInClinic(?string $clinicId, PlanModule $module): bool
    {
        return in_array($module, $this->modulesOfClinicId($clinicId), true);
    }

    // Cobrado o plano menor na renovação, a troca não guarda mais o preço a pedir ao gateway e só espera o
    // fim do período pago no maior.
    public function awaitsPeriodEnd(ClinicSubscription $subscription): bool
    {
        return $subscription->scheduled_plan !== null
            && $subscription->gateway_plan_change_price_id === null
            && $subscription->plan->isAbove($subscription->scheduled_plan);
    }

    // O plano menor já cobrado vale a partir do fim do período pago no maior, antes de a rotina gravá-lo.
    public function downgradeDueAt(ClinicSubscription $subscription, CarbonInterface $at): bool
    {
        return $this->awaitsPeriodEnd($subscription) && $subscription->scheduled_change_at?->lessThanOrEqualTo($at) === true;
    }

    public function planAt(ClinicSubscription $subscription, CarbonInterface $at): PlanCode
    {
        return $this->downgradeDueAt($subscription, $at) ? $subscription->scheduled_plan : $subscription->plan;
    }

    public function visiblePermissions(User $user): array
    {
        $modules = $this->modulesOfClinicId($user->clinic_id);

        return $user->getAllPermissions()
            ->pluck('name')
            ->filter(fn (string $name): bool => PermissionName::tryFrom($name)?->isCoveredBy($modules) ?? true)
            ->values()
            ->all();
    }

    // Com a chave desligada a marca não restringe: a comissão nasce como sempre nasceu.
    // Marca nula com o módulo: a clínica o tem desde que nasceu, sem limite para trás.
    public function financialModuleCovers(Clinic $clinic, CarbonInterface $moment): bool
    {
        if (! $this->enforcesModules()) {
            return true;
        }

        if (! $this->hasModule($clinic, PlanModule::Financial)) {
            return false;
        }

        $since = $clinic->financial_module_since;

        return $since === null || $moment->greaterThanOrEqualTo($since);
    }

    // A marca segue o plano, não a chave: ligar a chave depois não pode abrir comissão para o passado.
    // Uma mudança dentro de outra (a conversão que concede o plano) conta uma vez só, pela de fora. Contam
    // o plano que vale e o gravado, que divergem enquanto o menor já cobrado vale sem a rotina tê-lo gravado.
    public function trackFinancialModuleSince(Clinic $clinic, Closure $change): mixed
    {
        if (isset($this->trackedClinics[$clinic->id])) {
            return $change();
        }

        $had = $this->financialModuleState($clinic);
        $result = $this->whileTracking($clinic->id, $change);
        $current = $this->clinics->find($clinic->id) ?? $clinic;

        if ($this->financialModuleState($current) !== $had) {
            $this->clinics->setFinancialModuleSince($current, now());
        }

        return $result;
    }

    // Nascer sem o módulo grava o instante: um upgrade posterior não pode herdar o "sem limite".
    public function settleFinancialModuleSinceAtBirth(Clinic $clinic, Closure $setup): Clinic
    {
        $clinic = $this->whileTracking($clinic->id, $setup);

        return $this->clinics->setFinancialModuleSince($clinic, $this->financialModuleState($clinic)[0] ? null : now());
    }

    public function forget(string $clinicId): void
    {
        unset($this->plannedModules[$clinicId]);
    }

    public function overview(): array
    {
        $current = $this->subscriptions->currentByClinic();
        $overview = [];

        foreach ($this->clinics->allByName() as $clinic) {
            $subscription = $current->get($clinic->id);
            $overview[] = [$clinic, $this->resolve($clinic, $subscription, withRecommendation: false), $subscription];
        }

        return $overview;
    }

    private function whileTracking(string $clinicId, Closure $change): mixed
    {
        $this->trackedClinics[$clinicId] = true;

        try {
            return $change();
        } finally {
            unset($this->trackedClinics[$clinicId]);
            $this->forget($clinicId);
        }
    }

    private function financialModuleState(Clinic $clinic): array
    {
        $subscription = $this->subscriptionFor($clinic);
        $effective = $this->resolve($clinic, $subscription, withRecommendation: false)->code;
        $recorded = $subscription !== null && $this->downgradeDueAt($subscription, now()) ? $subscription->plan : $effective;

        return [
            in_array(PlanModule::Financial, $effective->modules(), true),
            in_array(PlanModule::Financial, $recorded->modules(), true),
        ];
    }

    private function modulesOfClinicId(?string $clinicId): array
    {
        return $this->enforcedModules($clinicId, fn (): ?Clinic => $this->clinics->find($clinicId));
    }

    private function enforcedModules(?string $clinicId, Closure $clinic): array
    {
        if (! $this->enforcesModules()) {
            return PlanModule::cases();
        }

        if ($clinicId === null) {
            return [];
        }

        [$modules, $until] = $this->plannedModules[$clinicId] ?? [null, null];

        if ($modules !== null && ($until === null || now()->lessThan($until))) {
            return $modules;
        }

        return ($this->plannedModules[$clinicId] = $this->plannedModulesOf($clinic()))[0];
    }

    private function plannedModulesOf(?Clinic $clinic): array
    {
        if ($clinic === null) {
            return [[], null];
        }

        $subscription = $this->subscriptionFor($clinic);
        $until = $subscription !== null && $this->awaitsPeriodEnd($subscription) && $subscription->scheduled_change_at?->isFuture() === true
            ? $subscription->scheduled_change_at
            : null;

        return [$this->resolve($clinic, $subscription, withRecommendation: false)->code->modules(), $until];
    }

    private function subscriptionFor(Clinic $clinic): ?ClinicSubscription
    {
        return $clinic->access_status->isConvertible() ? null : $this->subscriptions->currentFor($clinic->id);
    }

    private function resolve(Clinic $clinic, ?ClinicSubscription $subscription, bool $withRecommendation): EffectivePlan
    {
        if ($clinic->access_status->isConvertible()) {
            return $this->plan($clinic, self::TRIAL_PLAN, PlanSource::Trial, recommended: $withRecommendation ? $this->recommendedAfterTrial($clinic) : null);
        }

        if ($subscription === null) {
            return $this->plan($clinic, self::UNSUBSCRIBED_PLAN, null);
        }

        if ($this->downgradeDueAt($subscription, now())) {
            return $this->plan(
                $clinic,
                $subscription->scheduled_plan,
                $subscription->source->planSource(),
                $subscription->scheduled_interval ?? $subscription->interval,
            );
        }

        return $this->plan(
            $clinic,
            $subscription->plan,
            $subscription->source->planSource(),
            $subscription->interval,
            $this->scheduledChange($subscription),
        );
    }

    private function plan(Clinic $clinic, PlanCode $code, ?PlanSource $source, ?BillingInterval $interval = null, ?ScheduledPlanChange $scheduledChange = null, ?PlanCode $recommended = null): EffectivePlan
    {
        return new EffectivePlan(
            $code,
            $interval,
            $source,
            $this->enforcesModules() ? $code->modules() : PlanModule::cases(),
            $clinic->founder_pricing === true,
            $scheduledChange,
            $recommended,
        );
    }

    private function enforcesModules(): bool
    {
        return (bool) config('billing.enforce_modules', true);
    }

    private function scheduledChange(ClinicSubscription $subscription): ?ScheduledPlanChange
    {
        if ($subscription->scheduled_plan === null || $subscription->scheduled_change_at === null) {
            return null;
        }

        return new ScheduledPlanChange(
            $subscription->scheduled_plan,
            $subscription->scheduled_interval,
            $subscription->scheduled_change_at,
        );
    }

    private function recommendedAfterTrial(Clinic $clinic): PlanCode
    {
        return $this->commissions->existsForClinic($clinic->id) || $this->users->hasPortalAccountInClinic($clinic->id)
            ? PlanCode::Profissional
            : PlanCode::Essencial;
    }
}
