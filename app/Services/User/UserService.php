<?php

declare(strict_types=1);

namespace App\Services\User;

use App\Models\User;
use App\Notifications\InviteUserNotification;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Spatie\Permission\PermissionRegistrar;

class UserService
{
    /**
     * Lista usuários da mesma clínica do admin com paginação e filtros opcionais.
     *
     * @return LengthAwarePaginator<User>
     */
    public function list(User $admin, ?string $search = null): LengthAwarePaginator
    {
        return User::query()
            ->where('clinic_id', $admin->clinic_id)
            ->where('id', '!=', $admin->id)
            ->when($search, fn ($q) => $q->where(function ($q) use ($search): void {
                $q->where('name', 'ilike', "%{$search}%")
                    ->orWhere('email', 'ilike', "%{$search}%");
            }))
            ->with('roles')
            ->orderBy('name')
            ->paginate(15);
    }

    /**
     * Cria usuário na clínica do admin e envia e-mail de convite para definição de senha.
     *
     * @throws \DomainException quando o e-mail já existe
     */
    public function create(User $admin, string $name, string $email, string $role): User
    {
        if (User::withTrashed()->where('email', $email)->exists()) {
            throw new \DomainException('E-mail já está em uso.');
        }

        app(PermissionRegistrar::class)->setPermissionsTeamId($admin->clinic_id);

        $user = User::create([
            'name' => $name,
            'email' => $email,
            'password' => Str::random(32),
            'clinic_id' => $admin->clinic_id,
            'is_active' => true,
            'email_verified_at' => null,
        ]);

        $user->assignRole($role);

        $token = Password::broker('invites')->createToken($user);
        $user->notify(new InviteUserNotification($token, $email, $admin->name));

        return $user->load('roles');
    }

    /**
     * Edita nome, papel e/ou status do usuário.
     *
     * @throws \DomainException quando tentativa de inativar o único admin ativo
     */
    public function update(User $admin, User $user, string $name, string $role, bool $isActive): User
    {
        $this->assertNotLastAdmin($admin, $user, $isActive);

        app(PermissionRegistrar::class)->setPermissionsTeamId($admin->clinic_id);

        $user->update(['name' => $name, 'is_active' => $isActive]);

        $user->syncRoles([$role]);

        return $user->fresh(['roles']);
    }

    /**
     * Garante que desativar $user não deixe a clínica sem nenhum admin ativo.
     *
     * @throws \DomainException
     */
    private function assertNotLastAdmin(User $admin, User $user, bool $isActive): void
    {
        if ($isActive) {
            return;
        }

        if (! $user->hasRole('admin')) {
            return;
        }

        if (! $user->is_active) {
            return;
        }

        $activeAdmins = User::where('clinic_id', $admin->clinic_id)
            ->where('is_active', true)
            ->whereHas('roles', fn ($q) => $q->where('name', 'admin'))
            ->count();

        if ($activeAdmins <= 1) {
            throw new \DomainException('A clínica deve ter ao menos 1 admin ativo.');
        }
    }
}
