<?php

declare(strict_types=1);

namespace App\Enums;

enum CatalogSyncOutcome: string
{
    case Created = 'created';

    case Linked = 'linked';

    case Conflict = 'conflict';

    case Failed = 'failed';

    public function label(): string
    {
        return match ($this) {
            self::Created => 'produto criado no gateway',
            self::Linked => 'produto já existia no gateway, vinculado',
            self::Conflict => 'produto do gateway com o mesmo externalId tem outro preço ou ciclo, nada vinculado',
            self::Failed => 'gateway indisponível, ver log',
        };
    }

    public function succeeded(): bool
    {
        return match ($this) {
            self::Created, self::Linked => true,
            self::Conflict, self::Failed => false,
        };
    }
}
