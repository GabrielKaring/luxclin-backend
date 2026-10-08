<?php

declare(strict_types=1);

namespace App\Enums;

enum TrialRoutineOutcome: string
{
    case Expired = 'expired';

    case Warned = 'warned';

    case WarningSkipped = 'warning_skipped';

    case WarningUndelivered = 'warning_undelivered';

    case Purged = 'purged';

    case Unchanged = 'unchanged';

    case Failed = 'failed';

    public function label(): string
    {
        return match ($this) {
            self::Expired => 'teste vencido',
            self::Warned => 'owner avisado da eliminação',
            self::WarningSkipped => 'sem owner, aviso não enviado',
            self::WarningUndelivered => 'aviso não entregue, e-mail do owner bloqueado',
            self::Purged => 'eliminada',
            self::Unchanged => 'estado mudou antes do processamento, nada feito',
            self::Failed => 'falhou, ver log',
        };
    }
}
