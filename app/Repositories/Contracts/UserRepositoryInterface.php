<?php

declare(strict_types=1);

namespace App\Repositories\Contracts;

use App\Models\User;
use App\Repositories\Attributes\WithoutClinic;
use Carbon\CarbonInterface;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Collection;

interface UserRepositoryInterface extends ScopedByClinic
{
    public function paginate(string $clinicId, ?string $search = null): LengthAwarePaginator;

    #[WithoutClinic('Login, Passport, convite, reset de senha e troca de e-mail localizam a conta antes de haver clínica no contexto.')]
    public function find(string $id): ?User;

    public function findForClinic(string $clinicId, string $id): ?User;

    #[WithoutClinic('Trava a linha de um usuário já localizado: o próprio ator, o titular de um token ou o profissional já conferido na clínica.')]
    public function lockForUpdate(string $id): void;

    #[WithoutClinic('Trava profissionais já localizados na clínica, para serializar a escrita da agenda e da equipe.')]
    public function lockForNoKeyUpdate(array $ids): void;

    /**
     * Trava a linha até o fim da transação e recarrega o modelo com o estado que ela tem agora.
     */
    public function lockInClinicAndRefresh(string $clinicId, User $user): void;

    #[WithoutClinic('Login, Passport, reset de senha e convite partem do e-mail, que é único no sistema todo.')]
    public function findByEmail(string $email): ?User;

    #[WithoutClinic('O e-mail é único no sistema todo, inclusive entre contas apagadas, então a checagem enxerga todas as clínicas.')]
    public function emailExistsIncludingTrashed(string $email, ?string $ignoreId = null): bool;

    public function findByRoleInClinic(string $clinicId, string $role): ?User;

    public function allByRoleInClinic(string $clinicId, string $role): Collection;

    public function professionalsForClinic(string $clinicId): Collection;

    public function isProfessionalInClinic(string $userId, string $clinicId): bool;

    public function loadProfessionalListing(User $professional): User;

    public function syncActiveProceduresAsProfessional(User $professional, array $procedureIds): void;

    #[WithoutClinic('Grava um usuário novo, sem ler os existentes; a clínica vem nos dados.')]
    public function create(array $data): User;

    public function update(User $user, array $data): User;

    public function delete(User $user): void;

    public function markEmailVerified(User $user): User;

    public function setLoginLock(User $user, ?CarbonInterface $lockedAt): void;

    #[WithoutClinic('Grava no registro do próprio usuário autenticado.')]
    public function markSetupTourCompleted(string $id, CarbonInterface $at): ?CarbonInterface;

    /**
     * Serializa, até o fim da transação, quem conta e desativa os admins ativos da clínica.
     */
    public function lockActiveAdminsForTransaction(string $clinicId): void;

    public function countActiveAdmins(string $clinicId): int;

    public function hasPortalAccountInClinic(string $clinicId): bool;

    public function hasRoleInClinic(string $userId, string $clinicId, array $roles): bool;

    /**
     * Lê travada; a ficha removida só volta quando não há outra com o CPF.
     */
    public function findByCpfAndClinicForUpdate(string $cpf, string $clinicId): ?User;

    /**
     * Lê travada até o fim da transação, inclusive a ficha removida.
     */
    public function findInClinicWithTrashedForUpdate(string $clinicId, string $id): ?User;
}
