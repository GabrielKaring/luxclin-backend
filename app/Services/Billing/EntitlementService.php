<?php

declare(strict_types=1);

namespace App\Services\Billing;

use App\Enums\PlanCode;
use App\Enums\PlanModule;
use App\Enums\PlanSource;
use App\Models\Clinic;
use App\Models\ClinicSubscription;
use App\Repositories\Contracts\ClinicRepositoryInterface;
use App\Repositories\Contracts\ClinicSubscriptionRepositoryInterface;
use App\Repositories\Contracts\CommissionRepositoryInterface;
use App\Repositories\Contracts\UserRepositoryInterface;

class EntitlementService
{
    private const TRIAL_PLAN = PlanCode::Profissional;

    private const UNSUBSCRIBED_PLAN = PlanCode::Essencial;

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
            config('billing.enforce_modules', true) ? $code->modules() : PlanModule::cases(),
            $clinic->founder_pricing === true,
            $this->scheduledChange($subscription),
            $recommended,
        );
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
