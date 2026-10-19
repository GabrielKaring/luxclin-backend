<?php

declare(strict_types=1);

namespace App\Services\Clinic;

use App\DTOs\Clinic\OnboardingSession;
use App\Enums\ClinicDocumentRefusal;
use App\Enums\InvitationContext;
use App\Enums\OnboardingStep;
use App\Enums\PasswordChangeOrigin;
use App\Exceptions\ClinicOnboardingException;
use App\Exceptions\InvalidInvitationException;
use App\Models\Clinic;
use App\Models\User;
use App\Notifications\ClinicOnboardingNotification;
use App\Repositories\Contracts\ClinicBusinessHourRepositoryInterface;
use App\Repositories\Contracts\ClinicRepositoryInterface;
use App\Repositories\Contracts\InvitationTokenRepositoryInterface;
use App\Repositories\Contracts\UserRepositoryInterface;
use App\Services\Auth\AuthService;
use App\Services\Auth\PasswordAuditLog;
use App\Services\Mail\DeliverabilityGuard;
use App\Support\Cnpj;
use App\Support\Cpf;
use App\Support\Zip;
use Closure;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use LogicException;

/**
 * Conduz o cadastro da clínica recém-provisionada, um passo por vez.
 *
 * Cada passo grava só o que lhe pertence e avança o estado na mesma transação:
 * dado gravado sem o passo avançar faria o owner reescrever o que já preencheu,
 * e o contrário o deixaria adiante de um passo que não aconteceu.
 */
class ClinicOnboardingService
{
    private const OWNER_ROLE = 'owner';

    public function __construct(
        private readonly ClinicRepositoryInterface $clinics,
        private readonly UserRepositoryInterface $users,
        private readonly ClinicBusinessHourRepositoryInterface $businessHours,
        private readonly InvitationTokenRepositoryInterface $invitations,
        private readonly AuthService $auth,
        private readonly OnboardingInvitationIssuer $invitationIssuer,
        private readonly ClinicRegistrationService $registrations,
        private readonly DeliverabilityGuard $deliverability,
        private readonly PasswordAuditLog $audit,
        private readonly ClinicTrialService $trials,
    ) {}

    public function resendInvitation(string $email): void
    {
        $owner = $this->users->findByEmail($email);

        if ($owner === null || ! $owner->is_active || $owner->clinic_id === null) {
            return;
        }

        if (! $this->users->hasRoleInClinic($owner->id, $owner->clinic_id, [self::OWNER_ROLE])) {
            return;
        }

        $clinic = $this->clinics->find($owner->clinic_id);

        if ($clinic === null || $clinic->onboarding_step->isCompleted()) {
            return;
        }

        if (! $this->deliverability->allows($owner->email, ClinicOnboardingNotification::class)) {
            return;
        }

        $this->invitationIssuer->issueFor($clinic, $owner);
    }

    /**
     * Abre o link do onboarding: estabelece a sessão do owner e informa onde ele parou.
     *
     * O link é o do convite ou o da confirmação do cadastro público. O segundo
     * primeiro cria a clínica e emite o convite, que é trocado na mesma
     * transação: se a sessão não sai, a clínica também não fica.
     *
     * @throws ValidationException quando o link não vale mais
     */
    public function openInvitation(string $token): OnboardingSession
    {
        return DB::transaction(fn (): OnboardingSession => $this->exchangeInvitation(
            $this->registrations->confirm($token) ?? $token,
        ));
    }

    private function exchangeInvitation(string $invitationToken): OnboardingSession
    {
        $ownerId = $this->invitations->findPendingUserId(
            $invitationToken,
            InvitationContext::CLINIC_ONBOARDING,
        );

        $owner = $ownerId === null ? null : $this->users->find($ownerId);

        if ($owner === null || ! $owner->is_active) {
            $this->refuseInvitation();
        }

        $clinic = $this->clinics->find($owner->clinic_id)
            ?? throw new LogicException("O owner {$owner->id} não tem clínica.");

        if ($clinic->onboarding_step->isCompleted()) {
            $this->refuseInvitation();
        }

        if ($clinic->onboarding_step === OnboardingStep::Registered) {
            $clinic = $this->clinics->update($clinic, ['onboarding_step' => OnboardingStep::SettingPassword]);
        }

        try {
            $tokens = $this->auth->exchangeOnboardingInvitation($invitationToken);
        } catch (InvalidInvitationException) {
            $this->refuseInvitation();
        }

        return new OnboardingSession($tokens, $clinic->onboarding_step);
    }

    private function refuseInvitation(): never
    {
        throw ValidationException::withMessages([
            'token' => ['Link inválido ou expirado. Solicite um novo convite.'],
        ]);
    }

    public function setPassword(User $owner, string $password): Clinic
    {
        $clinic = $this->advance($owner, OnboardingStep::SettingPassword, function () use ($owner, $password): array {
            $this->users->update($owner, ['password' => $password]);

            $this->users->markEmailVerified($owner);

            return [];
        });

        $this->audit->changed($owner, PasswordChangeOrigin::ONBOARDING);

        return $clinic;
    }

    /**
     * @param  array{name: string, cpf: string, phone: string}  $data
     */
    public function setProfile(User $owner, array $data): Clinic
    {
        return $this->advance($owner, OnboardingStep::ProfileSetup, function () use ($owner, $data): array {
            $this->users->update($owner, [
                'name' => $data['name'],
                'cpf' => Cpf::digits($data['cpf']),
                'phone' => $data['phone'],
            ]);

            return [];
        });
    }

    /**
     * A clínica que já nasceu com CNPJ só pode reinformá-lo: ele foi conferido
     * por quem a provisionou, e o cadastro inicial não é caminho para trocá-lo.
     *
     * O índice único de `document` é a última guarda: duas clínicas submetendo o
     * mesmo CNPJ ao mesmo tempo passam ambas pela validação, e a perdedora recebe
     * o mesmo erro de campo que receberia se tivesse chegado depois.
     *
     * @param  array{legal_name: string, document: string, phone: string, zip_code: string, street: string, number: string, complement?: string|null, district: string, city: string, state: string}  $data
     *
     * @throws ValidationException quando o CNPJ diverge do já cadastrado ou pertence a outra clínica
     */
    public function setClinicData(User $owner, array $data): Clinic
    {
        $document = Cnpj::normalize($data['document']);

        try {
            return DB::transaction(fn (): Clinic => $this->trials->documentInformed(
                $this->advance($owner, OnboardingStep::ClinicSetup, function (Clinic $clinic) use ($data, $document): array {
                    if ($clinic->document !== null && Cnpj::normalize($clinic->document) !== $document) {
                        throw ValidationException::withMessages([
                            'document' => [ClinicDocumentRefusal::LOCKED->message()],
                        ]);
                    }

                    return [
                        'legal_name' => $data['legal_name'],
                        'document' => $document,
                        'phone' => $data['phone'],
                        'zip_code' => Zip::digits($data['zip_code']),
                        'street' => $data['street'],
                        'number' => $data['number'],
                        'complement' => $data['complement'] ?? null,
                        'district' => $data['district'],
                        'city' => $data['city'],
                        'state' => mb_strtoupper($data['state']),
                    ];
                }),
            ));
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['document' => [ClinicDocumentRefusal::TAKEN->message()]]);
        }
    }

    /**
     * @param  array{timezone: string, opening_time: string, closing_time: string, uses_commission: bool}  $data
     */
    public function setPreferences(User $owner, array $data): Clinic
    {
        return $this->advance($owner, OnboardingStep::Preferences, function (Clinic $clinic) use ($data): array {
            $this->businessHours->applyWindowForClinic(
                $clinic->id,
                $data['opening_time'],
                $data['closing_time'],
            );

            return [
                'timezone' => $data['timezone'],
                'opening_time' => $data['opening_time'],
                'closing_time' => $data['closing_time'],
                'uses_commission' => $data['uses_commission'],
            ];
        });
    }

    /**
     * Grava o passo e avança o estado numa transação só.
     *
     * @param  Closure(Clinic): array<string, mixed>  $write
     *
     * @throws ClinicOnboardingException quando o passo submetido não é o atual
     * @throws ModelNotFoundException
     */
    private function advance(User $owner, OnboardingStep $submitted, Closure $write): Clinic
    {
        $clinic = $this->clinics->find($owner->clinic_id) ?? throw new ModelNotFoundException;

        if (! $clinic->onboarding_step->accepts($submitted)) {
            throw ClinicOnboardingException::stepOutOfOrder($clinic->onboarding_step);
        }

        return DB::transaction(function () use ($owner, $clinic, $submitted, $write): Clinic {
            $attributes = $write($clinic);

            $next = $submitted->next() ?? throw new LogicException("O passo {$submitted->value} não tem sucessor.");

            $attributes['onboarding_step'] = $next;

            if ($next->isCompleted()) {
                $attributes['onboarding_completed_at'] = now();

                // O crédito morre junto com a finalidade, na mesma transação que
                // a encerra — recusar no resgate é a segunda linha de defesa, não
                // a única.
                $this->invitations->discardPending($owner->id, InvitationContext::CLINIC_ONBOARDING);
            }

            return $this->clinics->update($clinic, $attributes);
        });
    }
}
