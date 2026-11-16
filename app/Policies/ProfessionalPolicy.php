<?php

declare(strict_types=1);

namespace App\Policies;

use App\Enums\ClinicRole;
use App\Enums\PermissionName;
use App\Models\User;
use App\Repositories\Contracts\UserRepositoryInterface;
use Illuminate\Auth\Access\Response;

class ProfessionalPolicy
{
    public function __construct(
        private readonly UserRepositoryInterface $users,
    ) {}

    /**
     * Cadastrar com outro papel é dar acesso de equipe, que é de quem gere usuários.
     */
    public function create(User $auth, ClinicRole $role): Response
    {
        return $role === ClinicRole::Professional || $auth->can(PermissionName::UsersManage->value)
            ? Response::allow()
            : Response::deny();
    }

    public function view(User $auth, User $professional): Response
    {
        return $this->users->isProfessionalInClinic($professional->id, $auth->clinic_id)
            ? Response::allow()
            : Response::denyAsNotFound();
    }

    /**
     * Mexer no owner é gerir a conta de quem responde pela clínica, que é de quem gere usuários.
     */
    public function update(User $auth, User $professional): Response
    {
        $visible = $this->view($auth, $professional);

        if ($visible->denied()) {
            return $visible;
        }

        return $professional->hasRole('owner') && ! $auth->can(PermissionName::UsersManage->value)
            ? Response::deny()
            : Response::allow();
    }

    /**
     * Reenviar o status atual não é mudança, e fica liberado para quem edita os
     * próprios dados ou os do owner mandar o formulário inteiro.
     */
    public function changeActivation(User $auth, User $professional, bool $isActive): Response
    {
        if ($isActive === $professional->is_active) {
            return Response::allow();
        }

        return $professional->id === $auth->id || $professional->hasRole('owner')
            ? Response::deny()
            : Response::allow();
    }
}
