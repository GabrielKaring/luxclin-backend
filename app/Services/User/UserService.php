<?php

declare(strict_types=1);

namespace App\Services\User;

use App\Enums\ClinicRole;
use App\Exceptions\ResourceConflictException;
use App\Models\User;
use App\Notifications\InviteUserNotification;
use App\Repositories\Contracts\PermissionAuditRepositoryInterface;
use App\Repositories\Contracts\TokenRepositoryInterface;
use App\Repositories\Contracts\UserRepositoryInterface;
use App\Services\Appointment\AppointmentReviewFlagging;
use App\Services\Mail\DeliverabilityGuard;
use App\Services\Mail\MailConfigurationGuard;
use Closure;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\PermissionRegistrar;

class UserService
{
    private const LAST_ADMIN_MESSAGE = 'A clínica deve ter ao menos 1 admin ativo.';

    public function __construct(
        private readonly UserRepositoryInterface $users,
        private readonly DeliverabilityGuard $deliverability,
        private readonly AppointmentReviewFlagging $reviewFlagging,
        private readonly PermissionAuditRepositoryInterface $audit,
        private readonly InviteAuditLog $inviteAudit,
        private readonly MailConfigurationGuard $mailConfiguration,
        private readonly AccountDeletion $accountDeletion,
        private readonly TokenRepositoryInterface $tokens,
        private readonly InviteSendLimiter $inviteLimiter,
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

        $this->assertDeliverable($email);
        $this->inviteLimiter->consume($admin->clinic_id);

        app(PermissionRegistrar::class)->setPermissionsTeamId($admin->clinic_id);
        $clinicRole = ClinicRole::from($role);

        $user = DB::transaction(function () use ($name, $email, $admin, $clinicRole, $withinTransaction): User {
            $user = $this->users->create([
                'name' => $name,
                'email' => $email,
                'password' => Str::random(32),
                'clinic_id' => $admin->clinic_id,
                'is_active' => true,
                'email_verified_at' => null,
            ]);

            $user->assignRole($clinicRole->value);
            $this->audit->recordUserRoleAssigned($admin, $user, $clinicRole);

            if ($withinTransaction !== null) {
                $withinTransaction($user);
            }

            return $user;
        });

        $this->sendInvite($admin, $user, $clinicRole);

        return $user->load('roles');
    }

    /**
     * Gera um link novo de convite, o que invalida o anterior, e o envia de novo.
     */
    public function resendInvite(User $author, User $invitee): User
    {
        if ($invitee->email_verified_at !== null) {
            throw new ResourceConflictException('Este usuário já ativou a conta.');
        }

        if (! $invitee->is_active) {
            throw new ResourceConflictException('Reative o usuário antes de reenviar o convite.');
        }

        $this->assertDeliverable($invitee->email);

        $this->sendInvite($author, $invitee, ClinicRole::from($invitee->getRoleNames()->first()));
        $this->inviteAudit->resent($invitee, $author);

        return $invitee->load('roles');
    }

    public function delete(User $user): void
    {
        if ($user->is_active) {
            throw new ResourceConflictException('Desative o usuário antes de excluí-lo.');
        }

        $this->accountDeletion->delete($user);
    }

    /**
     * @param  (Closure(User): void)|null  $withinTransaction
     */
    public function update(User $admin, User $user, string $name, string $role, bool $isActive, ?Closure $withinTransaction = null): User
    {
        app(PermissionRegistrar::class)->setPermissionsTeamId($admin->clinic_id);

        DB::transaction(function () use ($admin, $user, $name, $isActive, $role, $withinTransaction): void {
            $this->lockAndKeepAnActiveAdmin($user, $isActive, keepsAdminRole: ClinicRole::from($role)->keepsClinicAdministration());
            $previousRole = $user->load('roles')->getRoleNames()->first();

            $this->applyActivation($user, ['name' => $name], $isActive);

            $user->syncRoles([$role]);

            if ($previousRole !== $role) {
                $this->audit->recordUserRoleChanged($admin, $user, $previousRole, ClinicRole::from($role));
            }

            if ($withinTransaction !== null) {
                $withinTransaction($user);
            }
        });

        return $user->fresh(['roles']);
    }

    /**
     * Grava os atributos e o status; desativar o último admin ativo é recusado, e desativar
     * encerra as sessões da conta e manda os agendamentos futuros em aberto para revisão.
     * Roda na transação de quem chama.
     *
     * @param  array<string, mixed>  $attributes
     * @return int|null quantos foram para revisão, ou null quando a chamada não desativou
     */
    public function updateWithActivation(User $user, array $attributes, bool $isActive): ?int
    {
        $this->lockAndKeepAnActiveAdmin($user, $isActive, keepsAdminRole: true);

        return $this->applyActivation($user, $attributes, $isActive);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function applyActivation(User $user, array $attributes, bool $isActive): ?int
    {
        $deactivating = $user->is_active && ! $isActive;

        $this->users->update($user, [...$attributes, 'is_active' => $isActive]);

        if (! $deactivating) {
            return null;
        }

        $this->tokens->revokeAllSessions($user->id);

        return $this->reviewFlagging->flagForDeactivatedProfessional($user);
    }

    private function assertDeliverable(string $email): void
    {
        if ($this->deliverability->blocking($email) !== null) {
            throw ValidationException::withMessages(['email' => DeliverabilityGuard::BLOCKED_ADDRESS_MESSAGE]);
        }
    }

    /**
     * A configuração de envio é conferida antes do token: trocá-lo invalida o link anterior.
     */
    private function sendInvite(User $inviter, User $invitee, ClinicRole $role): void
    {
        $this->mailConfiguration->ensureCanDispatch();

        $token = Password::broker('invites')->createToken($invitee);
        $invitee->notify(new InviteUserNotification($token, $invitee->email, $inviter->name, $inviter->clinic->name, $role));
    }

    /**
     * A linha do alvo é travada antes da trava de admins da clínica, em todo caminho, e a decisão
     * usa o estado dela depois de travada: admin que outra requisição já desativou não conta.
     */
    private function lockAndKeepAnActiveAdmin(User $user, bool $isActive, bool $keepsAdminRole): void
    {
        $this->users->lockInClinicAndRefresh($user->clinic_id, $user);

        $losesAdmin = $user->is_active && $user->hasRole(ClinicRole::Admin->value) && (! $isActive || ! $keepsAdminRole);

        if (! $losesAdmin) {
            return;
        }

        $this->users->lockActiveAdminsForTransaction($user->clinic_id);

        if ($this->users->countActiveAdmins($user->clinic_id) <= 1) {
            throw ValidationException::withMessages([$isActive ? 'role' : 'is_active' => self::LAST_ADMIN_MESSAGE]);
        }
    }
}
