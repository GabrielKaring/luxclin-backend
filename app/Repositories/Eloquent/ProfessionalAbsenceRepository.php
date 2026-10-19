<?php

declare(strict_types=1);

namespace App\Repositories\Eloquent;

use App\Models\ProfessionalAbsence;
use App\Repositories\Contracts\ProfessionalAbsenceRepositoryInterface;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

class ProfessionalAbsenceRepository implements ProfessionalAbsenceRepositoryInterface
{
    public function notEndedForProfessional(string $clinicId, string $professionalId, CarbonInterface $moment): Collection
    {
        return $this->forProfessional($clinicId, $professionalId)
            ->where('ends_at', '>', $moment)
            ->orderBy('starts_at')
            ->orderBy('id')
            ->get();
    }

    public function overlappingBetween(string $clinicId, CarbonInterface $from, CarbonInterface $to): Collection
    {
        return ProfessionalAbsence::query()
            ->where('clinic_id', $clinicId)
            ->overlapping($from, $to)
            ->get();
    }

    public function overlapsForProfessional(
        string $clinicId,
        string $professionalId,
        CarbonInterface $from,
        CarbonInterface $to,
        ?string $ignoreId = null,
    ): bool {
        return $this->forProfessional($clinicId, $professionalId)
            ->overlapping($from, $to)
            ->when($ignoreId, fn (Builder $query) => $query->whereKeyNot($ignoreId))
            ->exists();
    }

    public function findForProfessional(string $clinicId, string $professionalId, string $id): ?ProfessionalAbsence
    {
        return $this->forProfessional($clinicId, $professionalId)
            ->whereKey($id)
            ->first();
    }

    public function create(array $data): ProfessionalAbsence
    {
        return ProfessionalAbsence::create($data)->fresh();
    }

    public function update(ProfessionalAbsence $absence, array $data): ProfessionalAbsence
    {
        $absence->update($data);

        return $absence->fresh();
    }

    public function delete(ProfessionalAbsence $absence): void
    {
        $absence->delete();
    }

    /**
     * @return Builder<ProfessionalAbsence>
     */
    private function forProfessional(string $clinicId, string $professionalId): Builder
    {
        return ProfessionalAbsence::query()
            ->where('clinic_id', $clinicId)
            ->where('user_id', $professionalId);
    }
}
