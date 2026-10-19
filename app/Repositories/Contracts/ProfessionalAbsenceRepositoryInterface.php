<?php

declare(strict_types=1);

namespace App\Repositories\Contracts;

use App\Models\ProfessionalAbsence;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Collection;

interface ProfessionalAbsenceRepositoryInterface
{
    /**
     * Ausências que ainda não terminaram em `$moment`, pela data de início.
     *
     * @return Collection<int, ProfessionalAbsence>
     */
    public function notEndedForProfessional(string $clinicId, string $professionalId, CarbonInterface $moment): Collection;

    /**
     * Ausências de todos os profissionais da clínica que se sobrepõem a [from, to).
     *
     * @return Collection<int, ProfessionalAbsence>
     */
    public function overlappingBetween(string $clinicId, CarbonInterface $from, CarbonInterface $to): Collection;

    public function overlapsForProfessional(
        string $clinicId,
        string $professionalId,
        CarbonInterface $from,
        CarbonInterface $to,
        ?string $ignoreId = null,
    ): bool;

    public function findForProfessional(string $clinicId, string $professionalId, string $id): ?ProfessionalAbsence;

    public function create(array $data): ProfessionalAbsence;

    public function update(ProfessionalAbsence $absence, array $data): ProfessionalAbsence;

    public function delete(ProfessionalAbsence $absence): void;
}
