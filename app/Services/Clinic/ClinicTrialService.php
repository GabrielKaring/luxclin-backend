<?php

declare(strict_types=1);

namespace App\Services\Clinic;

use App\Enums\ClinicAccessStatus;
use App\Enums\TrialActivity;
use App\Exceptions\ClinicTrialException;
use App\Models\Clinic;
use App\Repositories\Contracts\ClinicRepositoryInterface;
use App\Repositories\Contracts\TrialAuditRepositoryInterface;
use App\Support\Cnpj;
use Illuminate\Support\Facades\DB;

class ClinicTrialService
{
    public function __construct(
        private readonly ClinicRepositoryInterface $clinics,
        private readonly TrialAuditRepositoryInterface $audit,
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
            ClinicAccessStatus::TrialExpired => new ClinicAccess(
                $status,
                $clinic->trial_ends_at,
                $clinic->trial_ends_at?->copy()->addDays((int) config('trial.purge_after_days')),
            ),
            ClinicAccessStatus::Active => new ClinicAccess($status, null, null),
        };
    }

    public function allowsWrites(Clinic $clinic): bool
    {
        return $this->effectiveStatus($clinic)->allowsWrites();
    }

    public function effectiveStatus(Clinic $clinic): ClinicAccessStatus
    {
        return match ($clinic->access_status) {
            ClinicAccessStatus::Trial => $clinic->trial_ends_at?->isFuture() === false
                ? ClinicAccessStatus::TrialExpired
                : ClinicAccessStatus::Trial,
            ClinicAccessStatus::TrialExpired, ClinicAccessStatus::Active => $clinic->access_status,
        };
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
