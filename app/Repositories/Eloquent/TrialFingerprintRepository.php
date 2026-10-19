<?php

declare(strict_types=1);

namespace App\Repositories\Eloquent;

use App\Enums\TrialFingerprintKind;
use App\Models\TrialFingerprint;
use App\Repositories\Contracts\TrialFingerprintRepositoryInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

class TrialFingerprintRepository implements TrialFingerprintRepositoryInterface
{
    private const LOCK_NAMESPACE = 'trial_fingerprint';

    public function lockForTransaction(TrialFingerprintKind $kind, string $digest): void
    {
        DB::select('select pg_advisory_xact_lock(hashtextextended(?, 0))', [self::LOCK_NAMESPACE.':'.$kind->value.':'.$digest]);
    }

    public function record(TrialFingerprintKind $kind, string $digest, string $clinicId): void
    {
        TrialFingerprint::query()->insertOrIgnore([
            'id' => (new TrialFingerprint)->newUniqueId(),
            'kind' => $kind->value,
            'digest' => $digest,
            'origin_clinic_id' => $clinicId,
            'created_at' => now(),
        ]);
    }

    public function existsForAnotherClinic(TrialFingerprintKind $kind, string $digest, ?string $ownClinicId): bool
    {
        return TrialFingerprint::query()
            ->where('kind', $kind)
            ->where('digest', $digest)
            ->when($ownClinicId !== null, fn (Builder $query): Builder => $query->where('origin_clinic_id', '!=', $ownClinicId))
            ->exists();
    }
}
