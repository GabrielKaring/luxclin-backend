<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Enums\ProcedureCategory;
use App\Models\ProfessionalAbsence;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin User
 */
class ProfessionalResource extends JsonResource
{
    private ?int $flaggedForReview = null;

    public function withFlaggedForReview(?int $flagged): self
    {
        $this->flaggedForReview = $flagged;

        return $this;
    }

    public function toArray(Request $request): array
    {
        $procedures = $this->proceduresAsProfessional;

        return [
            'id' => $this->id,
            'name' => $this->name,
            'email' => $this->email,
            'role' => $this->getRoleNames()->first(),
            'is_owner' => $this->hasRole('owner'),
            'is_active' => $this->is_active,
            'pending_activation' => is_null($this->email_verified_at),
            'job_title' => $this->professionalProfile?->job_title,
            'council_registration' => $this->professionalProfile?->council_registration,
            'specialties' => array_map(
                fn (ProcedureCategory $category): array => ['value' => $category->value, 'label' => $category->label()],
                ProcedureCategory::distinctInCaseOrder($procedures->pluck('category')),
            ),
            'procedure_ids' => $procedures->pluck('id')->values(),
            'upcoming_appointments_count' => $this->upcoming_appointments_count,
            'current_absence' => $this->absenceOrNull($this->currentAbsence),
            'next_absence' => $this->absenceOrNull($this->nextAbsence),
            ...($this->flaggedForReview === null ? [] : ['flagged_for_review' => $this->flaggedForReview]),
        ];
    }

    private function absenceOrNull(?ProfessionalAbsence $absence): ?ProfessionalAbsenceResource
    {
        return $absence === null ? null : new ProfessionalAbsenceResource($absence);
    }
}
