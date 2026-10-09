<?php

declare(strict_types=1);

namespace App\Enums;

enum ClinicDocumentRefusal: string
{
    case TAKEN = 'taken';

    case LOCKED = 'locked';

    case REMOVAL = 'removal';

    public function message(): string
    {
        return match ($this) {
            self::TAKEN => 'Este CNPJ já está cadastrado em outra clínica.',
            self::LOCKED => 'O CNPJ desta clínica já está cadastrado e não pode ser alterado aqui.',
            self::REMOVAL => 'O CNPJ da clínica não pode ser removido.',
        };
    }
}
