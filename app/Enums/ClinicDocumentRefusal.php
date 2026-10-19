<?php

declare(strict_types=1);

namespace App\Enums;

enum ClinicDocumentRefusal: string
{
    case TAKEN = 'taken';

    case LOCKED = 'locked';

    case REMOVAL = 'removal';

    case FROZEN = 'frozen';

    public function message(): string
    {
        return match ($this) {
            self::TAKEN => 'Este CNPJ já está cadastrado em outra clínica.',
            self::LOCKED => 'O CNPJ desta clínica já está cadastrado e não pode ser alterado aqui.',
            self::REMOVAL => 'O CNPJ da clínica não pode ser removido.',
            self::FROZEN => 'O CNPJ não pode ser trocado enquanto a clínica tem assinatura paga. Fale com o suporte para trocá-lo.',
        };
    }
}
