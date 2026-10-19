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
        $removed = $clinic->trashed() ? ' removida' : '';

        return new self(
            'O CNPJ '.Cnpj::format($clinic->document)." já pertence à clínica{$removed} {$clinic->name} ({$clinic->id})."
        );
    }

    public static function emailAlreadyUsed(string $email): self
    {
        return new self("O e-mail {$email} já está em uso por outro usuário.");
    }

    public static function ownerEmailDomainReserved(string $email, string $domain): self
    {
        return new self(
            "O domínio {$domain}, do e-mail {$email}, é reservado por padrão e não recebe e-mail. ".
            'Use um endereço real para o owner da clínica.'
        );
    }

    public static function ownerEmailDomainWithoutMx(string $email, string $domain): self
    {
        return new self(
            "O domínio {$domain}, do e-mail {$email}, não publica servidor de e-mail. ".
            'O convite de onboarding não chegaria, e a devolução queimaria a reputação do domínio de envio.'
        );
    }

    public static function createdConcurrently(): self
    {
        return new self('O CNPJ ou o e-mail do dono foi usado por outra criação ao mesmo tempo. Nada foi criado: confira se a clínica já existe antes de tentar de novo.');
    }

    public static function concurrencyConflict(): self
    {
        return new self('O banco abortou a criação por conflito com outra operação simultânea. Nada foi criado: tente de novo.');
    }

    public static function permissionCatalogMissing(): self
    {
        return new self('O catálogo de permissões não existe neste ambiente. Rode o RolesAndPermissionsSeeder antes de provisionar.');
    }

    public static function clinicNotFound(string $document): self
    {
        return new self('Nenhuma clínica cadastrada com o CNPJ '.Cnpj::format($document).'.');
    }

    public static function clinicHasNoOwner(Clinic $clinic): self
    {
        return new self("A clínica {$clinic->name} ({$clinic->id}) não tem usuário owner para convidar.");
    }

    public static function onboardingAlreadyCompleted(Clinic $clinic): self
    {
        return new self("O cadastro da clínica {$clinic->name} já foi concluído; não há o que reenviar.");
    }
}
