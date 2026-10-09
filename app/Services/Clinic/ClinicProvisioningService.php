<?php

declare(strict_types=1);

namespace App\Services\Clinic;

use App\DTOs\Clinic\ProvisionedClinicData;
use App\Enums\OnboardingStep;
use App\Exceptions\ClinicProvisioningException;
use App\Models\Clinic;
use App\Models\User;
use App\Repositories\Contracts\ClinicRepositoryInterface;
use App\Repositories\Contracts\RoleRepositoryInterface;
use App\Repositories\Contracts\UserRepositoryInterface;
use App\Services\Mail\Contracts\MxResolverInterface;
use App\Support\Cnpj;
use App\Support\Email;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Spatie\Permission\Exceptions\PermissionDoesNotExist;
use Spatie\Permission\PermissionRegistrar;

/**
 * Cria o tenant de uma clínica cliente e convida o owner a concluir o cadastro.
 *
 * Não depende de requisição HTTP nem de payload de gateway: hoje é chamado pelo comando de
 * provisionamento e pela confirmação do cadastro público e, quando o checkout existir, pelo
 * webhook de pagamento aprovado.
 */
class ClinicProvisioningService
{
    private const OWNER_ROLE = 'owner';

    public function __construct(
        private readonly ClinicRepositoryInterface $clinics,
        private readonly UserRepositoryInterface $users,
        private readonly RoleRepositoryInterface $roles,
        private readonly OnboardingInvitationIssuer $invitationIssuer,
        private readonly MxResolverInterface $mx,
        private readonly ClinicTrialService $trials,
    ) {}

    public function provision(string $clinicName, string $document, string $ownerName, string $ownerEmail, bool $trial = false): ProvisionedClinicData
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

        $this->refuseUndeliverableOwnerEmail($ownerEmail);

        [$clinic, $owner] = $this->createTenant($clinicName, $document, $ownerName, $ownerEmail, $trial);

        return new ProvisionedClinicData($clinic, $owner, $this->invitationIssuer->issueFor($clinic, $owner));
    }

    /**
     * Cria a clínica em teste de um cadastro público confirmado e devolve o
     * convite do owner em claro, sem e-mail: quem confirmou está com o link
     * aberto e troca o convite por sessão na mesma requisição.
     *
     * O CNPJ fica para o onboarding, e o endereço dispensa a consulta de MX
     * porque acabou de receber o link da confirmação.
     */
    public function provisionConfirmedRegistration(string $clinicName, string $ownerName, string $ownerEmail): string
    {
        [, $owner] = $this->createTenant($clinicName, null, $ownerName, $ownerEmail, true);

        return $this->invitationIssuer->issueUnsentFor($owner);
    }

    /**
     * @return array{Clinic, User}
     */
    private function createTenant(string $clinicName, ?string $document, string $ownerName, string $ownerEmail, bool $trial): array
    {
        return DB::transaction(function () use ($clinicName, $document, $ownerName, $ownerEmail, $trial): array {
            $clinic = $this->clinics->create([
                'name' => $clinicName,
                'document' => $document,
                'is_active' => true,
                'onboarding_step' => OnboardingStep::Registered,
            ]);

            if ($trial) {
                $clinic = $this->trials->start($clinic);
            }

            try {
                $this->roles->provisionClinicRoles($clinic->id);
            } catch (PermissionDoesNotExist) {
                throw ClinicProvisioningException::permissionCatalogMissing();
            }

            app(PermissionRegistrar::class)->setPermissionsTeamId($clinic->id);

            $owner = $this->users->create([
                'name' => $ownerName,
                'email' => $ownerEmail,
                'password' => Str::random(32),
                'clinic_id' => $clinic->id,
                'is_active' => true,
                'email_verified_at' => null,
            ]);

            $owner->assignRole(self::OWNER_ROLE);

            return [$clinic, $owner];
        });
    }

    private function refuseUndeliverableOwnerEmail(string $ownerEmail): void
    {
        $domain = Email::domain($ownerEmail);

        if ($domain === null) {
            return;
        }

        if (Email::isReservedDomain($domain)) {
            throw ClinicProvisioningException::ownerEmailDomainReserved($ownerEmail, $domain);
        }

        if ($this->mx->hasMailExchanger($domain) === false) {
            throw ClinicProvisioningException::ownerEmailDomainWithoutMx($ownerEmail, $domain);
        }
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

        if ($clinic->onboarding_step->isCompleted()) {
            throw ClinicProvisioningException::onboardingAlreadyCompleted($clinic);
        }

        return new ProvisionedClinicData($clinic, $owner, $this->invitationIssuer->issueFor($clinic, $owner));
    }
}
