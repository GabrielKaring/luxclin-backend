<?php

declare(strict_types=1);

namespace App\Services\Billing;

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

    // Módulos do plano por clínica, válidos até a próxima gravação da clínica ou da assinatura dela.
    private array $plannedModules = [];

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
    public function financialModuleCovers(Clinic $clinic, CarbonInterface $moment): bool
    {
        if (! $this->enforcesModules()) {
            return true;
        }

        $since = $clinic->financial_module_since;

        return $since !== null
            && $moment->greaterThanOrEqualTo($since)
            && $this->hasModule($clinic, PlanModule::Financial);
    }

    // A marca segue o plano, não a chave: ligar a chave depois não pode abrir comissão para o passado.
    public function refreshFinancialModuleSince(Clinic $clinic): Clinic
    {
        $this->forget($clinic->id);

        $hasFinancial = in_array(PlanModule::Financial, $this->plannedModulesOf($clinic), true);

        if ($hasFinancial === ($clinic->financial_module_since !== null)) {
            return $clinic;
        }

        return $this->clinics->setFinancialModuleSince($clinic, $hasFinancial ? now() : null);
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

        return $this->plannedModules[$clinicId] ??= $this->plannedModulesOf($clinic());
    }

    private function plannedModulesOf(?Clinic $clinic): array
    {
        if ($clinic === null) {
            return [];
        }

        $subscription = $clinic->access_status->isConvertible() ? null : $this->subscriptions->currentFor($clinic->id);

        return $this->resolve($clinic, $subscription, withRecommendation: false)->code->modules();
    }

    private function resolve(Clinic $clinic, ?ClinicSubscription $subscription, bool $withRecommendation): EffectivePlan
    {
        if ($clinic->access_status->isConvertible()) {
            return $this->plan($clinic, self::TRIAL_PLAN, PlanSource::Trial, recommended: $withRecommendation ? $this->recommendedAfterTrial($clinic) : null);
        }

        if ($subscription === null) {
            return $this->plan($clinic, self::UNSUBSCRIBED_PLAN, null);
        }

        return $this->plan(
            $clinic,
            $subscription->plan,
            $subscription->source->planSource(),
            $subscription,
        );
    }

    private function plan(Clinic $clinic, PlanCode $code, ?PlanSource $source, ?ClinicSubscription $subscription = null, ?PlanCode $recommended = null): EffectivePlan
    {
        return new EffectivePlan(
            $code,
            $subscription?->interval,
            $source,
            $this->enforcesModules() ? $code->modules() : PlanModule::cases(),
            $clinic->founder_pricing === true,
            $this->scheduledChange($subscription),
            $recommended,
        );
    }

    private function enforcesModules(): bool
    {
        return (bool) config('billing.enforce_modules', true);
    }

    private function scheduledChange(?ClinicSubscription $subscription): ?ScheduledPlanChange
    {
        if ($subscription?->scheduled_plan === null || $subscription->scheduled_change_at === null) {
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
