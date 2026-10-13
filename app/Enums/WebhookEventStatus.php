<?php

declare(strict_types=1);

namespace App\Enums;

enum WebhookEventStatus: string
{
    case Received = 'received';

    case Processed = 'processed';

    case Ignored = 'ignored';

    case Unmatched = 'unmatched';

    case Rejected = 'rejected';

    case Failed = 'failed';

    // Recebido e não concluído (queda no meio, gateway sem confirmar): a reentrega tenta de novo.
    public function awaitsProcessing(): bool
    {
        return match ($this) {
            self::Received, self::Failed => true,
            self::Processed, self::Ignored, self::Unmatched, self::Rejected => false,
        };
    }
}
