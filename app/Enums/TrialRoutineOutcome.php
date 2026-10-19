<?php

declare(strict_types=1);

namespace App\Enums;

enum TrialRoutineOutcome: string
{
    case Expired = 'expired';

    case ExpiredNoticeFailed = 'expired_notice_failed';

    case Warned = 'warned';

    case WarnedAdmin = 'warned_admin';

    case WarnedUnrecorded = 'warned_unrecorded';

    case WarnedPartially = 'warned_partially';

    case WarnedPartiallyUnrecorded = 'warned_partially_unrecorded';

    case Reminded = 'reminded';

    case RemindedAdmin = 'reminded_admin';

    case ReminderUndelivered = 'reminder_undelivered';

    case Retained = 'retained';

    case Purged = 'purged';

    case Unchanged = 'unchanged';

    case Failed = 'failed';

    public function label(): string
    {
        return match ($this) {
            self::Expired => 'teste vencido',
            self::ExpiredNoticeFailed => 'teste vencido, mas o aviso do fim do teste falhou, ver log',
            self::Warned => 'owners avisados da eliminação',
            self::WarnedAdmin => 'nenhum owner ativo recebe e-mail, admin avisado da eliminação',
            self::WarnedPartially => 'aviso de eliminação enviado só a parte dos destinatários, marca gravada; os demais ficam sem ele, ver log',
            self::WarnedPartiallyUnrecorded => 'aviso de eliminação enviado só a parte dos destinatários, e a clínica mudou (assinou) antes da marca: aviso sem marca, os demais ficam sem ele, ver log',
            self::WarnedUnrecorded => 'aviso de eliminação enviado, mas a clínica mudou (assinou) antes da marca: aviso sem marca, nada mais feito',
            self::Reminded => 'owners lembrados do fim do teste',
            self::RemindedAdmin => 'nenhum owner ativo recebe e-mail, admin lembrado do fim do teste',
            self::ReminderUndelivered => 'lembrete do fim do teste não enviado: nenhum owner ou admin ativo recebe e-mail; alerta ao operador',
            self::Retained => 'aviso não entregue, nenhum owner ou admin ativo recebe e-mail: clínica retida; alerta ao operador, um por janela',
            self::Purged => 'eliminada',
            self::Unchanged => 'estado mudou antes do processamento, nada feito',
            self::Failed => 'falhou, ver log',
        };
    }

    public function failed(): bool
    {
        return match ($this) {
            self::ExpiredNoticeFailed, self::WarnedPartially, self::WarnedPartiallyUnrecorded, self::Failed => true,
            self::Expired,
            self::Warned,
            self::WarnedAdmin,
            self::WarnedUnrecorded,
            self::Reminded,
            self::RemindedAdmin,
            self::ReminderUndelivered,
            self::Retained,
            self::Purged,
            self::Unchanged => false,
        };
    }
}
