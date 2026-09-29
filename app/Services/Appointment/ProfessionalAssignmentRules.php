<?php

declare(strict_types=1);

namespace App\Services\Appointment;

use App\Repositories\Contracts\UserRepositoryInterface;
use Illuminate\Validation\ValidationException;

class ProfessionalAssignmentRules
{
    public function __construct(
        private readonly UserRepositoryInterface $users,
    ) {}

    public function isActive(string $professionalId): bool
    {
        return $this->users->find($professionalId)?->is_active === true;
    }

    /**
     * @throws ValidationException
     */
    public function assertActive(string $professionalId): void
    {
        if (! $this->isActive($professionalId)) {
            throw ValidationException::withMessages([
                'professional_id' => ['O profissional está inativo.'],
            ]);
        }
    }
}
