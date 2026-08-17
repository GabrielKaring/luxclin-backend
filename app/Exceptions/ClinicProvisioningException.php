<?php

declare(strict_types=1);

namespace App\Exceptions;

use App\Models\Clinic;
use App\Support\Cnpj;
use RuntimeException;

class ClinicProvisioningException extends RuntimeException
{
    public static function invalidDocument(string $document): self
    {
        return new self("O CNPJ informado não é válido: {$document}.");
    }

    public static function documentAlreadyUsed(Clinic $clinic): self
    {
        return new self(
            'O CNPJ '.Cnpj::format($clinic->document)." já pertence à clínica {$clinic->name} ({$clinic->id})."
        );
    }

    public static function emailAlreadyUsed(string $email): self
    {
        return new self("O e-mail {$email} já está em uso por outro usuário.");
    }

    public static function ownerRoleMissing(): self
    {
        return new self('O papel owner não existe neste ambiente. Rode o RolesAndPermissionsSeeder antes de provisionar.');
    }

    public static function clinicNotFound(string $document): self
    {
        return new self('Nenhuma clínica cadastrada com o CNPJ '.Cnpj::format($document).'.');
    }

    public static function clinicHasNoOwner(Clinic $clinic): self
    {
        return new self("A clínica {$clinic->name} ({$clinic->id}) não tem usuário owner para convidar.");
    }

    public static function onboardingAlreadyStarted(Clinic $clinic): self
    {
        return new self("O owner da clínica {$clinic->name} já usou o convite de onboarding; não há o que reenviar.");
    }
}
