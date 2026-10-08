<?php

declare(strict_types=1);

namespace App\Services\Clinic;

use App\Enums\ClinicAccessStatus;
use App\Enums\ClinicRole;
use App\Enums\TrialActivity;
use App\Enums\TrialRoutineOutcome;
use App\Exceptions\ClinicTrialException;
use App\Models\Clinic;
use App\Notifications\TrialDeletionWarningNotification;
use App\Repositories\Contracts\ClinicRepositoryInterface;
use App\Repositories\Contracts\TrialAuditRepositoryInterface;
use App\Repositories\Contracts\UserRepositoryInterface;
use App\Support\Cnpj;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Spatie\Permission\PermissionRegistrar;

class ClinicTrialService
{
    public function __construct(
        private readonly ClinicRepositoryInterface $clinics,
        private readonly TrialAuditRepositoryInterface $audit,
        private readonly UserRepositoryInterface $users,
    ) {}

    public function start(Clinic $clinic): Clinic
    {
        return $this->transition($clinic, TrialActivity::Started, [
            'access_status' => ClinicAccessStatus::Trial,
            'trial_ends_at' => now()->addDays((int) config('trial.duration_days')),
        ]);
    }

    public function convert(string $document): Clinic
    {
        $document = Cnpj::normalize($document);

        return DB::transaction(function () use ($document): Clinic {
            $clinic = $this->clinics->findByDocumentForUpdate($document);

            if ($clinic === null) {
                throw ClinicTrialException::clinicNotFound($document);
            }

            if (! $clinic->access_status->isConvertible()) {
                throw ClinicTrialException::notInTrial($clinic);
            }

            return $this->transition($clinic, TrialActivity::Converted, [
                'access_status' => ClinicAccessStatus::Active,
                'trial_deletion_warned_at' => null,
            ]);
        });
    }

    public function accessOf(Clinic $clinic): ClinicAccess
    {
        $status = $this->effectiveStatus($clinic);

        return match ($status) {
            ClinicAccessStatus::Trial => new ClinicAccess($status, $clinic->trial_ends_at, null),
            ClinicAccessStatus::TrialExpired => new ClinicAccess($status, $clinic->trial_ends_at, $this->deletionAt($clinic)),
            ClinicAccessStatus::Active => new ClinicAccess($status, null, null),
        };
    }

    public function allowsWrites(Clinic $clinic): bool
    {
        return $this->effectiveStatus($clinic)->allowsWrites();
    }

    private function effectiveStatus(Clinic $clinic): ClinicAccessStatus
    {
        return match ($clinic->access_status) {
            ClinicAccessStatus::Trial => $clinic->trial_ends_at?->isFuture() === false
                ? ClinicAccessStatus::TrialExpired
                : ClinicAccessStatus::Trial,
            ClinicAccessStatus::TrialExpired, ClinicAccessStatus::Active => $clinic->access_status,
        };
    }

    /**
     * @return list<string>
     */
    public function idsDueForExpiration(CarbonInterface $now): array
    {
        return $this->clinics->trialIdsEndedBy($now);
    }

    /**
     * @return list<string>
     */
    public function idsDueForDeletionWarning(CarbonInterface $now): array
    {
        return $this->clinics->expiredTrialIdsAwaitingWarning(
            $now->copy()->subDays($this->purgeAfterDays() - $this->warningDays()),
        );
    }

    /**
     * @return list<string>
     */
    public function idsDueForPurge(CarbonInterface $now): array
    {
        return $this->clinics->expiredTrialIdsWarnedBy(
            $now->copy()->subDays($this->purgeAfterDays()),
            $now->copy()->subDays($this->warningDays()),
        );
    }

    /**
     * Relê a clínica com lock: uma conversão entre a seleção e a gravação vence.
     */
    public function expire(string $clinicId, CarbonInterface $now): bool
    {
        return DB::transaction(function () use ($clinicId, $now): bool {
            $clinic = $this->clinics->findForUpdate($clinicId);

            if ($clinic === null || ! $this->isDueForExpiration($clinic, $now)) {
                return false;
            }

            $this->transition($clinic, TrialActivity::Expired, [
                'access_status' => ClinicAccessStatus::TrialExpired,
            ]);

            return true;
        });
    }

    public function warnDeletion(string $clinicId, CarbonInterface $now): TrialRoutineOutcome
    {
        return DB::transaction(function () use ($clinicId, $now): TrialRoutineOutcome {
            $clinic = $this->clinics->findForUpdate($clinicId);

            if ($clinic === null || ! $this->isDueForDeletionWarning($clinic, $now)) {
                return TrialRoutineOutcome::Unchanged;
            }

            $outcome = $this->notifyOwnerOfDeletion($clinic, $now);

            if ($outcome === TrialRoutineOutcome::Warned) {
                $this->transition($clinic, TrialActivity::DeletionWarned, [
                    'trial_deletion_warned_at' => $now,
                ]);
            }

            return $outcome;
        });
    }

    private function notifyOwnerOfDeletion(Clinic $clinic, CarbonInterface $now): TrialRoutineOutcome
    {
        app(PermissionRegistrar::class)->setPermissionsTeamId($clinic->id);
        $owner = $this->users->findByRoleInClinic($clinic->id, ClinicRole::Owner->value);

        if ($owner === null) {
            Log::warning('Clínica com teste vencido sem owner: aviso de eliminação não enviado.', [
                'clinic_id' => $clinic->id,
            ]);

            return TrialRoutineOutcome::WarningSkipped;
        }

        $dispatched = $owner->notify(new TrialDeletionWarningNotification(
            $clinic->name,
            $this->deletionDate($clinic->trial_ends_at, $now),
            $clinic->timezone,
            $owner->email,
        ));

        if (! $dispatched) {
            Log::warning('Aviso de eliminação descartado pela guarda de entregabilidade: nada gravado.', [
                'clinic_id' => $clinic->id,
            ]);

            return TrialRoutineOutcome::WarningUndelivered;
        }

        return TrialRoutineOutcome::Warned;
    }

    /**
     * O fim + purge_after_days entra na data efetiva mesmo depois do aviso: se o prazo
     * for aumentado depois de avisar, a eliminação respeita o prazo novo.
     */
    public function isDueForPurge(Clinic $clinic, CarbonInterface $now): bool
    {
        $deletionAt = $this->deletionAt($clinic);

        return $clinic->access_status === ClinicAccessStatus::TrialExpired
            && $clinic->trial_deletion_warned_at !== null
            && $deletionAt !== null
            && $deletionAt->lessThanOrEqualTo($now);
    }

    private function isDueForExpiration(Clinic $clinic, CarbonInterface $now): bool
    {
        return $clinic->access_status === ClinicAccessStatus::Trial
            && $clinic->trial_ends_at?->lessThanOrEqualTo($now) === true;
    }

    private function isDueForDeletionWarning(Clinic $clinic, CarbonInterface $now): bool
    {
        $deletionAt = $this->deletionAt($clinic);

        return $clinic->access_status === ClinicAccessStatus::TrialExpired
            && $clinic->trial_deletion_warned_at === null
            && $deletionAt !== null
            && $deletionAt->copy()->subDays($this->warningDays())->lessThanOrEqualTo($now);
    }

    private function deletionAt(Clinic $clinic): ?CarbonInterface
    {
        return $this->deletionDate($clinic->trial_ends_at, $clinic->trial_deletion_warned_at);
    }

    /**
     * Com aviso, a eliminação nunca acontece antes de `warning_days` depois dele, mesmo que o aviso atrase.
     */
    private function deletionDate(?CarbonInterface $trialEndsAt, ?CarbonInterface $warnedAt): ?CarbonInterface
    {
        $deletionAt = $trialEndsAt?->copy()->addDays($this->purgeAfterDays());

        if ($deletionAt === null || $warnedAt === null) {
            return $deletionAt;
        }

        return $deletionAt->max($warnedAt->copy()->addDays($this->warningDays()));
    }

    private function purgeAfterDays(): int
    {
        return (int) config('trial.purge_after_days');
    }

    private function warningDays(): int
    {
        return (int) config('trial.warning_days');
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function transition(Clinic $clinic, TrialActivity $activity, array $data): Clinic
    {
        $from = $clinic->access_status;
        $clinic = $this->clinics->update($clinic, $data);

        $this->audit->recordTransition($clinic, $activity, $from);

        return $clinic;
    }
}
