<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * De onde partiu a escrita de senha, para a trilha de auditoria.
 *
 * Definir a primeira senha e trocar uma senha existente são eventos diferentes numa
 * investigação, e os seis fluxos chegam por caminhos distintos — por isso o valor
 * é gravado, e não inferido depois.
 */
enum PasswordChangeOrigin: string
{
    case CHANGE = 'change';

    case RESET = 'reset';

    case INVITE = 'invite';

    case ONBOARDING = 'onboarding';

    case PORTAL_REGISTER = 'portal_register';

    case PORTAL_LINK_APPROVED = 'portal_link_approved';

    public function isFirstAccess(): bool
    {
        return match ($this) {
            self::INVITE, self::ONBOARDING, self::PORTAL_REGISTER, self::PORTAL_LINK_APPROVED => true,
            self::CHANGE, self::RESET => false,
        };
    }
}
