<?php

declare(strict_types=1);

namespace App\Services\Clinic;

use App\DTOs\Billing\ManualSubscriptionGrant;
use App\DTOs\Clinic\ProvisionedClinicData;
use App\Enums\OnboardingStep;
use App\Enums\TrialFingerprintKind;
use App\Exceptions\ClinicProvisioningException;
use App\Models\Clinic;
use App\Models\ClinicRegistrationIntent;
use App\Models\User;
use App\Repositories\Contracts\ClinicRepositoryInterface;
use App\Repositories\Contracts\RoleRepositoryInterface;
use App\Repositories\Contracts\UserRepositoryInterface;
use App\Services\Billing\ManualSubscriptionService;
use App\Services\Mail\Contracts\MxResolverInterface;
use App\Support\Cnpj;
use App\Support\Email;
use Illuminate\Database\DeadlockException;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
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

    // Deadlock e falha de serialização: a transação foi abortada inteira e repetir pode dar certo.
    private const CONCURRENCY_SQLSTATES = ['40P01', '40001'];

    public function __construct(
        private readonly ClinicRepositoryInterface $clinics,
        private readonly UserRepositoryInterface $users,
        private readonly RoleRepositoryInterface $roles,
        private readonly OnboardingInvitationIssuer $invitationIssuer,
        private readonly MxResolverInterface $mx,
        private readonly ClinicTrialService $trials,
        private readonly TrialFingerprintService $fingerprints,
        private readonly ManualSubscriptionService $manualSubscriptions,
    ) {}

    public function provision(string $clinicName, string $document, string $ownerName, string $ownerEmail, bool $trial = false, ?ManualSubscriptionGrant $grant = null): ProvisionedClinicData
    {
        $document = Cnpj::normalize($document);

        if (! Cnpj::isValid($document)) {
            throw ClinicProvisioningException::invalidDocument($document);
        }

        $existing = $this->clinics->findByDocumentIncludingTrashed($document);

        if ($existing !== null) {
            throw ClinicProvisioningException::documentAlreadyUsed($existing);
        }

        if ($this->users->emailExistsIncludingTrashed($ownerEmail)) {
            throw ClinicProvisioningException::emailAlreadyUsed($ownerEmail);
        }

        $this->refuseUndeliverableOwnerEmail($ownerEmail);

        try {
            [$clinic, $owner] = $this->createTenant(['name' => $clinicName, 'document' => $document], $ownerName, $ownerEmail, $trial, $grant);
        } catch (UniqueConstraintViolationException) {
            throw ClinicProvisioningException::createdConcurrently();
        } catch (DeadlockException) {
            throw ClinicProvisioningException::concurrencyConflict();
        } catch (QueryException $e) {
            throw in_array($e->getCode(), self::CONCURRENCY_SQLSTATES, true)
                ? ClinicProvisioningException::concurrencyConflict()
                : $e;
        }

        return new ProvisionedClinicData($clinic, $owner, $this->invitationIssuer->issueFor($clinic, $owner));
    }

    /**
     * Cria a clínica de um cadastro público confirmado, em teste se o e-mail
     * ainda não teve um, e devolve o convite do owner em claro, sem e-mail:
     * quem confirmou está com o link aberto e troca o convite por sessão na
     * mesma requisição.
     */
    public function provisionConfirmedRegistration(ClinicRegistrationIntent $intent): string
    {
        [, $owner] = $this->createTenant([
            'name' => $intent->clinic_name,
            'document' => null,
            'terms_version' => $intent->terms_version,
            'terms_accepted_at' => $intent->terms_accepted_at,
            'terms_accepted_ip' => $intent->terms_accepted_ip,
        ], $intent->owner_name, $intent->email, true);

        return $this->invitationIssuer->issueUnsentFor($owner);
    }

    /**
     * @param  array<string, mixed>  $clinicAttributes  o que distingue a clínica: nome, CNPJ e, do cadastro público, o aceite
     * @return array{Clinic, User}
     */
    private function createTenant(array $clinicAttributes, string $ownerName, string $ownerEmail, bool $trial, ?ManualSubscriptionGrant $grant = null): array
    {
        return DB::transaction(function () use ($clinicAttributes, $ownerName, $ownerEmail, $trial, $grant): array {
            // Aliases do mesmo e-mail confirmados ao mesmo tempo: sem o lock, cada um confere a impressão antes de o outro gravá-la.
            // O CNPJ dispensa lock: o índice único de clinics.document já impede duas criações com o mesmo.
            $this->fingerprints->lockForTransaction(TrialFingerprintKind::Email, $ownerEmail);

            $clinic = $this->clinics->create([
                ...$clinicAttributes,
                'is_active' => true,
                'onboarding_step' => OnboardingStep::Registered,
            ]);

            if ($trial) {
                $clinic = $this->trials->start($clinic, $ownerEmail);
            } elseif ($grant !== null) {
                $this->manualSubscriptions->grantTo($clinic, $grant);
            }

            $this->fingerprints->remember($clinic->id, TrialFingerprintKind::Email, $ownerEmail);
            $this->fingerprints->remember($clinic->id, TrialFingerprintKind::Document, $clinic->document);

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
