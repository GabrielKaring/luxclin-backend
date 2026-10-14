<?php

declare(strict_types=1);

namespace App\Enums;

enum NoticeDelivery: string
{
    case Sent = 'sent';

    case SentToAdmin = 'sent_to_admin';

    case Skipped = 'skipped';

    case Undelivered = 'undelivered';

    case Failed = 'failed';

    public function label(): string
    {
        return match ($this) {
            self::Sent => 'enviado aos owners',
            self::SentToAdmin => 'nenhum owner ativo recebe e-mail, enviado a um admin',
            self::Skipped => 'já enviado ou não é mais devido',
            self::Undelivered => 'não enviado: nenhum owner ou admin ativo recebe e-mail; alerta ao operador',
            self::Failed => 'falhou, ver log',
        };
    }
}
