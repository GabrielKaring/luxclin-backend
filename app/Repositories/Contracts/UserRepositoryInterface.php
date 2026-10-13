<?php

declare(strict_types=1);

namespace App\Repositories\Contracts;

use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Collection;

interface UserRepositoryInterface extends ScopedByClinic
{
    public function paginate(string $clinicId, ?string $search = null): LengthAwarePaginator;

    public function find(string $id): ?User;

    public function lockForUpdate(string $id): void;

    /**
     * Trava em ordem de id contra quem agenda (FOR UPDATE), sem bloquear quem
     * só aponta para o usuário por chave estrangeira.
     *
     * @param  list<string>  $ids
     */
    public function lockForNoKeyUpdate(array $ids): void;

    public function findByEmail(string $email): ?User;

    public function emailExistsIncludingTrashed(string $email, ?string $ignoreId = null): bool;

    public function findByRoleInClinic(string $clinicId, string $role): ?User;

    /**
     * Independe do team corrente do Spatie, e por isso serve fora de requisição.
     * Do mais antigo para o mais novo.
     *
     * @return Collection<int, User>
     */
    public function allByRoleInClinic(string $clinicId, string $role): Collection;

    /**
     * @return Collection<int, User>
     */
    public function professionalsForClinic(string $clinicId): Collection;

    public function isProfessionalInClinic(string $userId, string $clinicId): bool;

    /**
     * Carrega no profissional as relações e contagens que a listagem traz.
     */
    public function loadProfessionalListing(User $professional): User;

    /**
     * Substitui só os vínculos do profissional com procedimentos ativos; os com
     * procedimentos inativos ou removidos continuam.
     *
     * @param  list<string>  $procedureIds
     */
    public function syncActiveProceduresAsProfessional(User $professional, array $procedureIds): void;

    public function create(array $data): User;

    public function update(User $user, array $data): User;

    public function markEmailVerified(User $user): User;

    public function setLoginLock(User $user, ?CarbonInterface $lockedAt): void;

    /**
     * Grava só a primeira conclusão e devolve o valor que ficou persistido.
     */
    public function markSetupTourCompleted(string $id, CarbonInterface $at): ?CarbonInterface;

    public function countActiveAdmins(string $clinicId): int;

    public function hasPortalAccountInClinic(string $clinicId): bool;

    /**
     * Indica se o usuário possui algum dos papéis informados atribuído naquela
     * clínica (teams do Spatie Permission).
     *
     * @param  list<string>  $roles
     */
    public function hasRoleInClinic(string $userId, string $clinicId, array $roles): bool;

    /**
     * Trava a ficha (FOR UPDATE) até o fim da transação, para que quem a
     * reivindica leia o e-mail e a senha já gravados por quem chegou antes.
     */
    public function findByCpfAndClinicForUpdate(string $cpf, string $clinicId): ?User;
}
