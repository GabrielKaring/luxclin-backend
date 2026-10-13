<?php

declare(strict_types=1);

namespace App\Services\Clinic;

use App\Enums\TrialFingerprintKind;
use App\Repositories\Contracts\TrialFingerprintRepositoryInterface;
use App\Support\TrialFingerprintDigest;

class TrialFingerprintService
{
    public function __construct(
        private readonly TrialFingerprintRepositoryInterface $fingerprints,
    ) {}

    public function lockForTransaction(TrialFingerprintKind $kind, ?string $value): void
    {
        if (blank($value)) {
            return;
        }

        $this->fingerprints->lockForTransaction($kind, TrialFingerprintDigest::of($kind, $value));
    }

    public function remember(string $clinicId, TrialFingerprintKind $kind, ?string $value): void
    {
        if (blank($value)) {
            return;
        }

        $this->fingerprints->record($kind, TrialFingerprintDigest::of($kind, $value), $clinicId);
    }

    public function usedByAnotherClinic(TrialFingerprintKind $kind, ?string $value, ?string $ownClinicId): bool
    {
        if (blank($value)) {
            return false;
        }

        return $this->fingerprints->existsForAnotherClinic($kind, TrialFingerprintDigest::of($kind, $value), $ownClinicId);
    }
}
