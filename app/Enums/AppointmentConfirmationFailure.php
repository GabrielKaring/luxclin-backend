<?php

declare(strict_types=1);

namespace App\Enums;

enum AppointmentConfirmationFailure: string
{
    case LINK_INVALID = 'CONFIRMATION_LINK_INVALID';

    case APPOINTMENT_CANCELLED = 'CONFIRMATION_APPOINTMENT_CANCELLED';

    case LINK_EXPIRED = 'CONFIRMATION_LINK_EXPIRED';

    case UNDER_REVIEW = 'CONFIRMATION_UNDER_REVIEW';

    public function message(): string
    {
        return match ($this) {
            self::LINK_INVALID => 'Este link não é válido. Confira se abriu o endereço completo do e-mail ou fale com a clínica.',
            self::APPOINTMENT_CANCELLED => 'Este atendimento foi cancelado. Para remarcar, fale com a clínica.',
            self::LINK_EXPIRED => 'Este link expirou.',
            self::UNDER_REVIEW => 'Este horário precisa ser revisto pela clínica. Aguarde o contato dela.',
        };
    }
}
