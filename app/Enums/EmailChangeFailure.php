<?php

declare(strict_types=1);

namespace App\Enums;

enum EmailChangeFailure: string
{
    case LINK_EXPIRED = 'EMAIL_CHANGE_LINK_EXPIRED';

    case LINK_USED = 'EMAIL_CHANGE_LINK_USED';

    case ADDRESS_TAKEN = 'EMAIL_ADDRESS_TAKEN';

    public function message(): string
    {
        return match ($this) {
            self::LINK_EXPIRED => 'Este link expirou ou não é mais válido. Peça um novo em Configurações → Segurança.',
            self::LINK_USED => 'Este link já foi usado.',
            self::ADDRESS_TAKEN => 'Este endereço passou a ser usado por outra conta. Seu e-mail atual continua valendo.',
        };
    }
}
