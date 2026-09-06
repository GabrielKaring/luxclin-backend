<?php

declare(strict_types=1);

namespace App\Services\User;

use App\Models\User;
use App\Notifications\InviteUserNotification;
use App\Repositories\Contracts\UserRepositoryInterface;
use App\Services\Mail\DeliverabilityGuard;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\PermissionRegistrar;

class UserService
{
    public function __construct(
        private readonly UserRepositoryInterface $users,
        private readonly DeliverabilityGuard $deliverability,
    ) {}

    public function list(User $admin, ?string $search = null): LengthAwarePaginator
    {
        return $this->users->paginate($admin->clinic_id, $search);
    }

    /**
     * Profissionais da clínica do usuário autenticado, para os filtros da agenda
     * e do financeiro. Inclui inativos: o financeiro precisa resolver o nome de
     * quem atendeu no passado e desde então foi desativado.
     *
     * @return Collection<int, User>
     */
    public function listProfessionals(User $actor): Collection
    {
        return $this->users->professionalsForClinic($actor->clinic_id);
    }

    /**
     * @param  array{phone: ?string}  $data
     */
    public function updateOwnProfile(User $user, array $data): User
    {
        return $this->users->update($user, ['phone' => $data['phone']]);
    }

    public function create(User $admin, string $name, string $email, string $role): User
    {
        if ($this->users->emailExistsIncludingTrashed($email)) {
            throw ValidationException::withMessages(['email' => 'E-mail já está em uso.']);
        }

        // Convite é ação de operador, e operador precisa saber que a mensagem não
        // vai chegar. Diferente do esqueci-minha-senha, onde a resposta é genérica
        // de propósito, aqui o silêncio faria o admin acreditar que convidou
        // alguém. A recusa vem antes de criar o usuário: conta sem convite
        // entregue é estado pela metade.
        if ($this->deliverability->blocking($email) !== null) {
            throw ValidationException::withMessages([
                'email' => 'Este e-mail foi devolvido pelo provedor e não recebe mensagens. Confirme o endereço com a pessoa.',
            ]);
        }

        app(PermissionRegistrar::class)->setPermissionsTeamId($admin->clinic_id);

        $user = DB::transaction(function () use ($name, $email, $admin, $role): User {
            $user = $this->users->create([
                'name' => $name,
                'email' => $email,
                'password' => Str::random(32),
                'clinic_id' => $admin->clinic_id,
                'is_active' => true,
                'email_verified_at' => null,
            ]);

            $user->assignRole($role);

            return $user;
        });

        $token = Password::broker('invites')->createToken($user);
        $user->notify(new InviteUserNotification($token, $user->email, $admin->name));

        return $user->load('roles');
    }

    public function update(User $admin, User $user, string $name, string $role, bool $isActive): User
    {
        $this->assertNotLastAdmin($admin, $user, $isActive);

        app(PermissionRegistrar::class)->setPermissionsTeamId($admin->clinic_id);

        $updated = DB::transaction(function () use ($user, $name, $isActive, $role): User {
            $updated = $this->users->update($user, ['name' => $name, 'is_active' => $isActive]);

            $updated->syncRoles([$role]);

            return $updated;
        });

        return $updated->fresh(['roles']);
    }

    private function assertNotLastAdmin(User $admin, User $user, bool $isActive): void
    {
        if ($isActive || ! $user->hasRole('admin') || ! $user->is_active) {
            return;
        }

        if ($this->users->countActiveAdmins($admin->clinic_id) <= 1) {
            throw ValidationException::withMessages(['is_active' => 'A clínica deve ter ao menos 1 admin ativo.']);
        }
    }
}
