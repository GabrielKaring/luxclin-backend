<?php

declare(strict_types=1);

namespace App\Services\Clinical;

use App\Enums\PermissionName;
use App\Models\User;
use App\Repositories\Contracts\ClinicalRecordRepositoryInterface;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Conteúdo clínico do paciente é de quem tem medical-records.full-access ou o atendeu; patients.view abre só o cadastro.
 */
class ClinicalAccess
{
    public function __construct(
        private readonly ClinicalRecordRepositoryInterface $records,
    ) {}

    public function ensureCanAccessClient(User $actor, User $client): void
    {
        $this->ensureClientOfClinic($actor, $client);

        if (! $this->hasFullAccess($actor)) {
            $this->ensureAttended($actor, $client);
        }
    }

    /**
     * Paciente de outra clínica, ou usuário que não é paciente, é indistinguível do inexistente.
     */
    public function ensureClientOfClinic(User $actor, User $client): void
    {
        if ($client->clinic_id !== $actor->clinic_id || ! $client->hasRole('client')) {
            throw new NotFoundHttpException;
        }
    }

    public function ensureAttended(User $actor, User $client): void
    {
        if (! $this->records->professionalHasAttended($actor->id, $client->id)) {
            throw new NotFoundHttpException;
        }
    }

    public function hasFullAccess(User $actor): bool
    {
        return $actor->can(PermissionName::MedicalRecordsFullAccess->value);
    }
}
