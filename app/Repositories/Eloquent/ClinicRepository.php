<?php

declare(strict_types=1);

namespace App\Repositories\Eloquent;

use App\Enums\ClinicAccessStatus;
use App\Models\Clinic;
use App\Repositories\Contracts\ClinicRepositoryInterface;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

class ClinicRepository implements ClinicRepositoryInterface
{
    public function find(string $id): ?Clinic
    {
        return Clinic::query()->find($id);
    }

    public function exists(string $id): bool
    {
        return Clinic::query()->whereKey($id)->exists();
    }

    public function activeIds(): array
    {
        return Clinic::query()
            ->where('is_active', true)
            ->orderBy('id')
            ->pluck('id')
            ->all();
    }

    public function allByName(): Collection
    {
        return Clinic::query()->orderBy('name')->orderBy('id')->get();
    }

    public function withAppointmentReminderOn(): Collection
    {
        return Clinic::query()->where('notify_appointment_reminder', true)->orderBy('id')->get();
    }

    public function findByDocument(string $document): ?Clinic
    {
        return Clinic::query()->where('document', $document)->first();
    }

    public function findByDocumentIncludingTrashed(string $document): ?Clinic
    {
        return Clinic::withTrashed()->where('document', $document)->first();
    }

    public function findByDocumentForUpdate(string $document): ?Clinic
    {
        return Clinic::query()->where('document', $document)->lockForUpdate()->first();
    }

    public function documentExistsIncludingTrashed(string $document, ?string $ignoreId = null): bool
    {
        return Clinic::withTrashed()
            ->where('document', $document)
            ->when($ignoreId !== null, fn (Builder $query) => $query->whereKeyNot($ignoreId))
            ->exists();
    }

    public function findForUpdate(string $id): ?Clinic
    {
        return Clinic::query()->whereKey($id)->lockForUpdate()->first();
    }

    public function trialIdsEndedBy(CarbonInterface $cutoff): array
    {
        return $this->idsOf(Clinic::query()
            ->where('access_status', ClinicAccessStatus::Trial)
            ->where('trial_ends_at', '<=', $cutoff));
    }

    public function runningTrialIdsEndingBy(CarbonInterface $now, CarbonInterface $cutoff): array
    {
        return $this->idsOf(Clinic::query()
            ->where('access_status', ClinicAccessStatus::Trial)
            ->where('trial_ends_at', '>', $now)
            ->where('trial_ends_at', '<=', $cutoff));
    }

    public function expiredTrialIdsAwaitingWarning(CarbonInterface $endedBy): array
    {
        return $this->idsOf($this->awaitingWarning($endedBy));
    }

    public function expiredTrialsAwaitingWarning(CarbonInterface $endedBy): Collection
    {
        return $this->awaitingWarning($endedBy)->orderBy('trial_ends_at')->orderBy('id')->get();
    }

    public function expiredTrialIdsWarnedBy(CarbonInterface $endedBy, CarbonInterface $warnedBy): array
    {
        return $this->idsOf(Clinic::query()
            ->where('access_status', ClinicAccessStatus::TrialExpired)
            ->where('trial_ends_at', '<=', $endedBy)
            ->where('trial_deletion_warned_at', '<=', $warnedBy));
    }

    public function idsFollowingSubscription(): array
    {
        return Clinic::query()
            ->whereIn('access_status', ClinicAccessStatus::followingSubscription())
            ->orderBy('id')
            ->pluck('id')
            ->all();
    }

    public function create(array $data): Clinic
    {
        return Clinic::create($data);
    }

    public function update(Clinic $clinic, array $data): Clinic
    {
        $clinic->update($data);

        return $clinic->fresh();
    }

    public function setFinancialModuleSince(Clinic $clinic, ?CarbonInterface $since): Clinic
    {
        $clinic->forceFill(['financial_module_since' => $since])->save();

        return $clinic;
    }

    public function markSettingsConfirmed(string $id, CarbonInterface $at): void
    {
        Clinic::query()
            ->whereKey($id)
            ->whereNull('clinic_settings_confirmed_at')
            ->update(['clinic_settings_confirmed_at' => $at]);
    }

    public function markSetupGuideCompleted(string $id, CarbonInterface $at): ?CarbonInterface
    {
        Clinic::query()
            ->whereKey($id)
            ->whereNull('setup_guide_completed_at')
            ->update(['setup_guide_completed_at' => $at]);

        return Clinic::query()->find($id, ['id', 'setup_guide_completed_at'])?->setup_guide_completed_at;
    }

    /**
     * @return Builder<Clinic>
     */
    private function awaitingWarning(CarbonInterface $endedBy): Builder
    {
        return Clinic::query()
            ->where('access_status', ClinicAccessStatus::TrialExpired)
            ->whereNull('trial_deletion_warned_at')
            ->where('trial_ends_at', '<=', $endedBy);
    }

    /**
     * @param  Builder<Clinic>  $query
     * @return list<string>
     */
    private function idsOf(Builder $query): array
    {
        return $query->orderBy('trial_ends_at')->orderBy('id')->pluck('id')->all();
    }
}
