<?php

declare(strict_types=1);

namespace App\Services\Billing;

use App\Enums\ClinicRole;
use App\Enums\PermissionName;
use App\Models\User;
use App\Repositories\Contracts\UserRepositoryInterface;

class ClinicBillingService
{
    public function __construct(
        private readonly UserRepositoryInterface $users,
    ) {}

    public function billingOf(User $viewer): ClinicBilling
    {
        $contact = $this->users->allByRoleInClinic($viewer->clinic_id, ClinicRole::Owner->value)
            ->first(fn (User $owner): bool => $owner->is_active);

        return new ClinicBilling(
            $viewer->can(PermissionName::BillingManage->value),
            $contact?->name,
        );
    }
}
