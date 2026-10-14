<?php

declare(strict_types=1);

namespace App\Services\Auth;

use App\DTOs\Portal\PortalRegistrationIntentData;
use App\Enums\PasswordChangeOrigin;
use App\Enums\PlanModule;
use App\Jobs\ProcessPortalRegistration;
use App\Models\Clinic;
use App\Models\PortalRegistrationIntent;
use App\Models\User;
use App\Notifications\PortalRegistrationAccountExistsNotification;
use App\Notifications\PortalRegistrationConfirmationNotification;
use App\Repositories\Contracts\ClinicRepositoryInterface;
use App\Repositories\Contracts\PortalRegistrationIntentRepositoryInterface;
use App\Repositories\Contracts\UserRepositoryInterface;
use App\Services\Billing\EntitlementService;
use App\Services\Clinic\ClinicAccessService;
use App\Services\Mail\DeliverabilityGuard;
use App\Support\Cpf;
use App\Support\Email;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\PermissionRegistrar;

class PortalRegistrationService
{
    private const TOKEN_LENGTH = 64;

    private const CLIENT_ROLE = 'client';

    public function __construct(
        private readonly PortalRegistrationIntentRepositoryInterface $intents,
        private readonly UserRepositoryInterface $users,
        private readonly ClinicRepositoryInterface $clinics,
        private readonly ClinicAccessService $access,
        private readonly DeliverabilityGuard $deliverability,
        private readonly AuthService $auth,
        private readonly PasswordAuditLog $audit,
        private readonly PermissionRegistrar $permissions,
        private readonly EntitlementService $entitlements,
    ) {}

    /**
     * A recusa da clínica fica na requisição porque responde pelo estado da
     * clínica, igual para qualquer pessoa. O que depende do endereço vai para o
     * job, para a resposta não mudar com ele.
     *
     * @throws ValidationException quando a clínica ainda não concluiu o cadastro, não aceita escrita (teste vencido, assinatura suspensa, cancelada ou bloqueada) ou não tem o portal no plano
     */
    public function register(string $clinicId, string $name, string $email, string $cpf, ?string $phone): void
    {
        $this->ensureClinicAcceptsRegistrations($clinicId);

        ProcessPortalRegistration::dispatch($clinicId, $name, $email, $cpf, $phone);
    }

    public function process(string $clinicId, string $name, string $email, string $cpf, ?string $phone): void
    {
        $clinic = $this->clinics->find($clinicId);

        // A clínica pode ter mudado entre a requisição e o job: sem intenção e sem e-mail se agora ela recusaria.
        if ($clinic === null || $this->clinicRefusal($clinic) !== null) {
            return;
        }

        $address = Email::normalize($email);

        if ($this->users->emailExistsIncludingTrashed($address)) {
            $this->deliverability->notifyAddress($address, new PortalRegistrationAccountExistsNotification($address));

            return;
        }

        $token = Str::random(self::TOKEN_LENGTH);
        $expireHours = (int) config('auth.registration_intent_expire_hours');

        $this->intents->save(new PortalRegistrationIntentData(
            clinicId: $clinicId,
            name: $name,
            email: $address,
            cpf: Cpf::digits($cpf),
            phone: $phone,
            token: $token,
            expiresAt: now()->addHours($expireHours),
        ));

        $this->deliverability->notifyAddress($address, new PortalRegistrationConfirmationNotification($token, $clinic->name, $address, $expireHours));
    }

    /**
     * @return array{user: User, tokens: array<string, mixed>}
     *
     * A violação de unicidade é a corrida com outra confirmação pelo mesmo
     * e-mail, ou pelo mesmo CPF na clínica sem ficha: quem perde recebe a
     * mesma recusa de qualquer link que não vira conta.
     *
     * @throws ValidationException quando o link não pode mais virar conta
     */
    public function confirm(string $token, string $password): array
    {
        try {
            $user = DB::transaction(function () use ($token, $password): User {
                $intent = $this->intents->findUnexpiredByTokenForUpdate($token, now());

                if ($intent === null || $this->users->emailExistsIncludingTrashed($intent->email)) {
                    $this->refuseConfirmation();
                }

                $clinic = $this->clinics->find($intent->clinic_id);

                if ($clinic === null || $this->clinicRefusal($clinic) !== null) {
                    $this->refuseConfirmation();
                }

                $this->permissions->setPermissionsTeamId($clinic->id);

                $user = $this->users->markEmailVerified($this->createOrClaimAccount($intent, $password));

                if (! $user->hasRole(self::CLIENT_ROLE)) {
                    $user->assignRole(self::CLIENT_ROLE);
                }

                $this->intents->delete($intent);

                return $user;
            });
        } catch (UniqueConstraintViolationException) {
            $this->refuseConfirmation();
        }

        $this->audit->changed($user, PasswordChangeOrigin::PORTAL_REGISTER);

        return ['user' => $user, 'tokens' => $this->auth->login($user->email, $password)];
    }

    /**
     * @return int quantas intenções vencidas foram apagadas
     */
    public function discardExpired(): int
    {
        return $this->intents->deleteExpiredBy(now());
    }

    /**
     * A ficha é lida travada: outra confirmação pelo mesmo CPF espera esta
     * transação e, ao ler, já encontra o e-mail gravado e cai na recusa.
     *
     * @throws ValidationException quando a ficha encontrada pelo CPF não é reivindicável
     */
    private function createOrClaimAccount(PortalRegistrationIntent $intent, string $password): User
    {
        $existing = $this->users->findByCpfAndClinicForUpdate($intent->cpf, $intent->clinic_id);

        if ($existing === null) {
            return $this->users->create([
                'name' => $intent->name,
                'email' => $intent->email,
                'password' => $password,
                'cpf' => $intent->cpf,
                'phone' => $intent->phone,
                'clinic_id' => $intent->clinic_id,
            ]);
        }

        if ($existing->trashed() || $existing->password !== null || $existing->email !== null || ! $existing->is_active) {
            $this->refuseConfirmation();
        }

        return $this->users->update($existing, [
            'email' => $intent->email,
            'password' => $password,
            'phone' => $intent->phone ?? $existing->phone,
        ]);
    }

    /**
     * @throws ValidationException
     */
    private function ensureClinicAcceptsRegistrations(string $clinicId): void
    {
        $clinic = $this->clinics->find($clinicId);
        $refusal = $clinic === null ? null : $this->clinicRefusal($clinic);

        if ($refusal !== null) {
            throw ValidationException::withMessages(['clinic_id' => [$refusal]]);
        }
    }

    private function clinicRefusal(Clinic $clinic): ?string
    {
        if (! $clinic->onboarding_step->isCompleted()) {
            return 'Esta clínica ainda não está atendendo pelo portal.';
        }

        // Mesma mensagem para o acesso e para o plano: o paciente não fica sabendo qual dos dois falta.
        if (! $this->access->allowsWrites($clinic) || ! $this->entitlements->hasModule($clinic, PlanModule::ClientPortal)) {
            return 'Esta clínica não está aceitando novos cadastros pelo portal.';
        }

        return null;
    }

    private function refuseConfirmation(): never
    {
        throw ValidationException::withMessages([
            'token' => ['Não foi possível concluir o cadastro com este link. Faça o cadastro de novo ou procure a clínica.'],
        ]);
    }
}
