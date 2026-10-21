<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Services\Billing\ClinicBilling;
use App\Services\Billing\EffectivePlan;
use App\Services\Clinic\ClinicAccess;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class UserResource extends JsonResource
{
    private ?ClinicAccess $clinicAccess = null;

    private bool $withSubscriptionDates = true;

    private ?EffectivePlan $clinicPlan = null;

    private ?ClinicBilling $clinicBilling = null;

    private ?array $visiblePermissions = null;

    public function withClinicAccess(?ClinicAccess $access): static
    {
        $this->clinicAccess = $access;

        return $this;
    }

    public function withoutSubscriptionDates(): static
    {
        $this->withSubscriptionDates = false;

        return $this;
    }

    public function withPermissions(array $permissions): static
    {
        $this->visiblePermissions = $permissions;

        return $this;
    }

    public function withClinicPlan(?EffectivePlan $plan, ?ClinicBilling $billing): static
    {
        $this->clinicPlan = $plan;
        $this->clinicBilling = $billing;

        return $this;
    }

    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'email' => $this->email,
            'pending_email' => $this->pending_email,
            'clinic_id' => $this->clinic_id,
            'clinic' => $this->whenLoaded('clinic', fn () => [
                'id' => $this->clinic->id,
                'name' => $this->clinic->name,
                'document' => $this->clinic->document,
                'timezone' => $this->clinic->timezone,
                'uses_commission' => $this->clinic->uses_commission,
                'onboarding_step' => $this->clinic->onboarding_step,
                'onboarding_completed' => $this->clinic->onboarding_step->isCompleted(),
                'access' => $this->when($this->clinicAccess !== null, fn (): ClinicAccessResource => $this->clinicAccessResource()),
                'plan' => $this->when($this->clinicPlan !== null, fn (): ClinicPlanResource => new ClinicPlanResource($this->clinicPlan)),
                'billing' => $this->when($this->clinicBilling !== null, fn (): ClinicBillingResource => new ClinicBillingResource($this->clinicBilling)),
            ]),
            'roles' => $this->getRoleNames(),
            'permissions' => $this->visiblePermissions ?? $this->getAllPermissions()->pluck('name'),
            'is_active' => $this->is_active,
            'is_professional' => $this->professionalProfile !== null,
            'pending_activation' => is_null($this->email_verified_at),
            'email_verified_at' => $this->email_verified_at,
            'created_at' => $this->created_at,
            'setup_tour_completed_at' => $this->setup_tour_completed_at?->toISOString(),
        ];
    }

    private function clinicAccessResource(): ClinicAccessResource
    {
        $resource = new ClinicAccessResource($this->clinicAccess);

        return $this->withSubscriptionDates ? $resource : $resource->withoutSubscriptionDates();
    }
}
