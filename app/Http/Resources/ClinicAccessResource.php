<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Services\Clinic\ClinicAccess;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin ClinicAccess
 */
class ClinicAccessResource extends JsonResource
{
    private bool $withSubscriptionDates = true;

    public function withoutSubscriptionDates(): static
    {
        $this->withSubscriptionDates = false;

        return $this;
    }

    public function toArray(Request $request): array
    {
        return [
            'status' => $this->status->value,
            'trial_ends_at' => $this->trialEndsAt?->toISOString(),
            'deletion_at' => $this->deletionAt?->toISOString(),
            $this->mergeWhen($this->withSubscriptionDates, fn (): array => [
                'current_period_end' => $this->currentPeriodEnd?->toISOString(),
                'grace_ends_at' => $this->graceEndsAt?->toISOString(),
                'blocked_at' => $this->blockedAt?->toISOString(),
            ]),
        ];
    }
}
