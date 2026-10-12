<?php

declare(strict_types=1);

namespace App\Repositories\Eloquent;

use App\Enums\SubscriptionStatus;
use App\Models\ClinicSubscription;
use App\Repositories\Contracts\ClinicSubscriptionRepositoryInterface;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

class ClinicSubscriptionRepository implements ClinicSubscriptionRepositoryInterface
{
    // Sem o escopo do autenticado: no portal público, um bearer de outra clínica faria a
    // consulta voltar vazia, e a clínica pedida pareceria ativa e sem assinatura.
    public function currentFor(string $clinicId): ?ClinicSubscription
    {
        return ClinicSubscription::query()
            ->withoutGlobalScope('tenant')
            ->where('clinic_id', $clinicId)
            ->where('status', SubscriptionStatus::Active)
            ->first();
    }

    public function currentByClinic(): Collection
    {
        return ClinicSubscription::query()
            ->where('status', SubscriptionStatus::Active)
            ->get()
            ->keyBy('clinic_id');
    }

    public function existsForClinic(string $clinicId): bool
    {
        return ClinicSubscription::query()->where('clinic_id', $clinicId)->exists();
    }

    public function create(array $data): ClinicSubscription
    {
        return ClinicSubscription::query()->create($data);
    }

    public function end(ClinicSubscription $subscription, CarbonInterface $at): ClinicSubscription
    {
        $subscription->update([
            'status' => SubscriptionStatus::Ended,
            'ended_at' => $at,
        ]);

        return $subscription;
    }
}
