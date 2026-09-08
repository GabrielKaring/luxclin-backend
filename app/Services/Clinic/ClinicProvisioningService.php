<?php

declare(strict_types=1);

namespace App\Services\Clinic;

use App\DTOs\Clinic\ProvisionedClinicData;
use App\Enums\OnboardingStep;
use App\Exceptions\ClinicProvisioningException;
use App\Repositories\Contracts\ClinicRepositoryInterface;
use App\Repositories\Contracts\UserRepositoryInterface;
use App\Services\Mail\Contracts\MxResolverInterface;
use App\Support\Cnpj;
use App\Support\Email;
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
        private readonly OnboardingInvitationIssuer $invitationIssuer,
        private readonly MxResolverInterface $mx,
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

        $this->refuseOwnerEmailWithoutMx($ownerEmail);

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

        return new ProvisionedClinicData($clinic, $owner, $this->invitationIssuer->issueFor($clinic, $owner));
    }

    /**
     * Provisionamento também é ponto onde alguém digita o e-mail de outra
     * pessoa, e ele enfileira o convite de onboarding — então erro de domínio
     * aqui produz exatamente a devolução que a defesa de entregabilidade quer
     * evitar, e a defesa só aprende depois da primeira. Imprimir o link no
     * terminal torna o convite recuperável para o operador, não evita o bounce.
     *
     * A guarda **não** vale para o reenvio por CNPJ: lá o endereço vem do banco,
     * não do teclado, e a reemissão para endereço problemático é desejada,
     * porque o comando devolve o link fora do e-mail.
     */
    private function refuseOwnerEmailWithoutMx(string $ownerEmail): void
    {
        $domain = Email::domain($ownerEmail);

        if ($domain === null) {
            return;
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
