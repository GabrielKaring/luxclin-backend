<?php

declare(strict_types=1);

namespace App\Repositories\Contracts;

use App\Models\ClinicSubscription;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

interface ClinicSubscriptionRepositoryInterface
{
    public function find(string $id): ?ClinicSubscription;

    public function findForUpdate(string $id): ?ClinicSubscription;

    public function currentFor(string $clinicId): ?ClinicSubscription;

    public function currentByClinic(): Collection;

    public function existsForClinic(string $clinicId): bool;

    public function findByGatewayId(string $gatewaySubscriptionId): ?ClinicSubscription;

    public function findByGatewayIdForUpdate(string $gatewaySubscriptionId): ?ClinicSubscription;

    public function currentFromGateway(): Collection;

    public function findActivatedBy(string $gatewayCheckoutId): ?ClinicSubscription;

    public function create(array $data): ClinicSubscription;

    public function update(ClinicSubscription $subscription, array $data): ClinicSubscription;

    public function end(ClinicSubscription $subscription, CarbonInterface $at): ClinicSubscription;
}
