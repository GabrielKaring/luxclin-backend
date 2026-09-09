<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * De onde partiu a escrita de senha, para a trilha de auditoria.
 *
 * Definir a primeira senha e trocar uma senha existente são eventos diferentes numa
 * investigação, e os quatro fluxos chegam por caminhos distintos — por isso o valor
 * é gravado, e não inferido depois.
 */
enum PasswordChangeOrigin: string
{
    case CHANGE = 'change';

    case RESET = 'reset';

    case INVITE = 'invite';

    case ONBOARDING = 'onboarding';

    public function isFirstAccess(): bool
    {
        return match ($this) {
            self::INVITE, self::ONBOARDING => true,
            self::CHANGE, self::RESET => false,
        };
    }
}
