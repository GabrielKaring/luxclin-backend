<?php

declare(strict_types=1);

namespace App\Enums;

enum TrialRoutineOutcome: string
{
    case Expired = 'expired';

    case Warned = 'warned';

    case WarnedAdmin = 'warned_admin';

    case Retained = 'retained';

    case Purged = 'purged';

    case Unchanged = 'unchanged';

    case Failed = 'failed';

    public function label(): string
    {
        return match ($this) {
            self::Expired => 'teste vencido',
            self::Warned => 'owner avisado da eliminação',
            self::WarnedAdmin => 'nenhum owner ativo recebe e-mail, admin avisado da eliminação',
            self::Retained => 'aviso não entregue, nenhum owner ou admin ativo recebe e-mail: clínica retida; alerta ao operador, um por janela',
            self::Purged => 'eliminada',
            self::Unchanged => 'estado mudou antes do processamento, nada feito',
            self::Failed => 'falhou, ver log',
        };
    }
}
