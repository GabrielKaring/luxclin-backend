<?php

declare(strict_types=1);

namespace App\Repositories\Contracts;

use App\Enums\TrialFingerprintKind;

interface TrialFingerprintRepositoryInterface
{
    public function lockForTransaction(TrialFingerprintKind $kind, string $digest): void;

    public function record(TrialFingerprintKind $kind, string $digest, string $clinicId): void;

    public function existsForAnotherClinic(TrialFingerprintKind $kind, string $digest, ?string $ownClinicId): bool;
}
