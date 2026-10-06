<?php

declare(strict_types=1);

namespace App\Services\User;

use App\Enums\ClinicRole;
use App\Models\User;
use App\Notifications\InviteUserNotification;
use App\Repositories\Contracts\PermissionAuditRepositoryInterface;
use App\Repositories\Contracts\UserRepositoryInterface;
use App\Services\Appointment\AppointmentReviewFlagging;
use App\Services\Mail\DeliverabilityGuard;
use Closure;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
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
        private readonly AppointmentReviewFlagging $reviewFlagging,
        private readonly PermissionAuditRepositoryInterface $audit,
    ) {}

    public function list(User $admin, ?string $search = null): LengthAwarePaginator
    {
        return $this->users->paginate($admin->clinic_id, $search);
    }

    /**
     * @param  array{phone: ?string}  $data
     */
    public function updateOwnProfile(User $user, array $data): User
    {
        return $this->users->update($user, ['phone' => $data['phone']]);
    }

    /**
     * @param  (Closure(User): void)|null  $withinTransaction
     */
    public function create(User $admin, string $name, string $email, string $role, ?Closure $withinTransaction = null): User
    {
        if ($this->users->emailExistsIncludingTrashed($email)) {
            throw ValidationException::withMessages(['email' => 'E-mail já está em uso.']);
        }

        if ($this->deliverability->blocking($email) !== null) {
            throw ValidationException::withMessages([
                'email' => 'Este e-mail foi devolvido pelo provedor e não recebe mensagens. Confirme o endereço com a pessoa.',
            ]);
        }

        app(PermissionRegistrar::class)->setPermissionsTeamId($admin->clinic_id);

        $user = DB::transaction(function () use ($name, $email, $admin, $role, $withinTransaction): User {
            $user = $this->users->create([
                'name' => $name,
                'email' => $email,
                'password' => Str::random(32),
                'clinic_id' => $admin->clinic_id,
                'is_active' => true,
                'email_verified_at' => null,
            ]);

            $user->assignRole($role);
            $this->audit->recordUserRoleAssigned($admin, $user, ClinicRole::from($role));

            if ($withinTransaction !== null) {
                $withinTransaction($user);
            }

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

        DB::transaction(function () use ($admin, $user, $name, $isActive, $role): void {
            $this->users->lockForNoKeyUpdate([$user->id]);
            $previousRole = $user->load('roles')->getRoleNames()->first();
            $staysActiveAsProfessional = $user->is_active && $isActive && $this->isProfessional($user);

            $this->updateWithActivation($user, ['name' => $name], $isActive);

            $user->syncRoles([$role]);

            if ($previousRole !== $role) {
                $this->audit->recordUserRoleChanged($admin, $user, $previousRole, ClinicRole::from($role));
            }

            if ($staysActiveAsProfessional && ! $this->isProfessional($user)) {
                $this->reviewFlagging->flagForDeactivatedProfessional($user);
            }
        });

        return $user->fresh(['roles']);
    }

    /**
     * Grava os atributos e o status; desativar manda os agendamentos futuros em aberto
     * para revisão. Roda na transação de quem chama.
     *
     * @param  array<string, mixed>  $attributes
     * @return int|null quantos foram para revisão, ou null quando a chamada não desativou
     */
    public function updateWithActivation(User $user, array $attributes, bool $isActive): ?int
    {
        $deactivating = $user->is_active && ! $isActive;

        $this->users->update($user, [...$attributes, 'is_active' => $isActive]);

        return $deactivating ? $this->reviewFlagging->flagForDeactivatedProfessional($user) : null;
    }

    private function isProfessional(User $user): bool
    {
        return $this->users->isProfessionalInClinic($user->id, $user->clinic_id);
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
