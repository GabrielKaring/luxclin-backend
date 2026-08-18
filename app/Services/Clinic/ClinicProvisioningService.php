<?php

declare(strict_types=1);

namespace App\Services\Clinic;

use App\DTOs\Clinic\ProvisionedClinicData;
use App\Enums\InvitationContext;
use App\Enums\OnboardingStep;
use App\Exceptions\ClinicProvisioningException;
use App\Models\Clinic;
use App\Models\User;
use App\Notifications\ClinicOnboardingNotification;
use App\Repositories\Contracts\ClinicRepositoryInterface;
use App\Repositories\Contracts\InvitationTokenRepositoryInterface;
use App\Repositories\Contracts\UserRepositoryInterface;
use App\Support\Cnpj;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Spatie\Permission\Exceptions\RoleDoesNotExist;
use Spatie\Permission\PermissionRegistrar;

/**
 * Cria o tenant de uma clínica cliente e convida o owner a concluir o cadastro.
 *
 * Não depende de requisição HTTP nem de payload de gateway: hoje é chamado pelo comando de
 * provisionamento e, quando o checkout existir, pelo webhook de pagamento aprovado.
 */
class ClinicProvisioningService
{
    private const OWNER_ROLE = 'owner';

    public function __construct(
        private readonly ClinicRepositoryInterface $clinics,
        private readonly UserRepositoryInterface $users,
        private readonly InvitationTokenRepositoryInterface $invitations,
    ) {}

    public function provision(string $clinicName, string $document, string $ownerName, string $ownerEmail): ProvisionedClinicData
    {
        $document = Cnpj::normalize($document);

        if (! Cnpj::isValid($document)) {
            throw ClinicProvisioningException::invalidDocument($document);
        }

        $existing = $this->clinics->findByDocument($document);

        if ($existing !== null) {
            throw ClinicProvisioningException::documentAlreadyUsed($existing);
        }

        if ($this->users->emailExistsIncludingTrashed($ownerEmail)) {
            throw ClinicProvisioningException::emailAlreadyUsed($ownerEmail);
        }

        [$clinic, $owner] = DB::transaction(function () use ($clinicName, $document, $ownerName, $ownerEmail): array {
            $clinic = $this->clinics->create([
                'name' => $clinicName,
                'document' => $document,
                'is_active' => true,
                'onboarding_step' => OnboardingStep::Registered,
            ]);

            app(PermissionRegistrar::class)->setPermissionsTeamId($clinic->id);

            $owner = $this->users->create([
                'name' => $ownerName,
                'email' => $ownerEmail,
                'password' => Str::random(32),
                'clinic_id' => $clinic->id,
                'is_active' => true,
                'email_verified_at' => null,
            ]);

            try {
                $owner->assignRole(self::OWNER_ROLE);
            } catch (RoleDoesNotExist) {
                throw ClinicProvisioningException::ownerRoleMissing();
            }

            return [$clinic, $owner];
        });

        return new ProvisionedClinicData($clinic, $owner, $this->invite($clinic, $owner));
    }

    public function resendInvitation(string $document): ProvisionedClinicData
    {
        $document = Cnpj::normalize($document);
        $clinic = $this->clinics->findByDocument($document);

        if ($clinic === null) {
            throw ClinicProvisioningException::clinicNotFound($document);
        }

        app(PermissionRegistrar::class)->setPermissionsTeamId($clinic->id);

        $owner = $this->users->findByRoleInClinic($clinic->id, self::OWNER_ROLE);

        if ($owner === null) {
            throw ClinicProvisioningException::clinicHasNoOwner($clinic);
        }

        if ($this->invitations->hasUsed($owner->id, InvitationContext::CLINIC_ONBOARDING)) {
            throw ClinicProvisioningException::onboardingAlreadyStarted($clinic);
        }

        return new ProvisionedClinicData($clinic, $owner, $this->invite($clinic, $owner));
    }

    private function invite(Clinic $clinic, User $owner): string
    {
        $token = Str::random(64);
        $context = InvitationContext::CLINIC_ONBOARDING;

        $this->invitations->discardPending($owner->id, $context);
        $this->invitations->store(
            $owner->id,
            $context,
            hash('sha256', $token),
            now()->addHours($context->expiresInHours()),
        );

        $owner->notify(new ClinicOnboardingNotification($token, $clinic->name));

        return ClinicOnboardingNotification::urlFor($token);
    }
}
