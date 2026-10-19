<?php

declare(strict_types=1);

namespace App\Repositories\Contracts;

interface SetupGuideRepositoryInterface
{
    /**
     * Convite ainda não aceito conta: o profissional já está cadastrado.
     */
    public function hasActiveProfessional(string $clinicId): bool;

    public function hasActiveRoomAndEquipment(string $clinicId): bool;

    public function hasProcedure(string $clinicId): bool;

    public function hasPatient(string $clinicId): bool;

    public function hasAppointment(string $clinicId): bool;
}
