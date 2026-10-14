<?php

declare(strict_types=1);

namespace App\Enums;

enum ClinicNotice: string
{
    case PaymentConfirmed = 'payment_confirmed';

    case PaymentFailed = 'payment_failed';

    case GraceReminder = 'grace_reminder';

    case Suspended = 'suspended';

    case BlockWarning = 'block_warning';

    case Blocked = 'blocked';

    case CancellationScheduled = 'cancellation_scheduled';

    case CancellationEffective = 'cancellation_effective';

    case DowngradeApplied = 'downgrade_applied';

    case TrialEnding = 'trial_ending';

    case TrialEnded = 'trial_ended';

    public function label(): string
    {
        return match ($this) {
            self::PaymentConfirmed => 'pagamento confirmado',
            self::PaymentFailed => 'falha de pagamento',
            self::GraceReminder => 'lembrete da tolerância',
            self::Suspended => 'suspensão',
            self::BlockWarning => 'aviso de bloqueio',
            self::Blocked => 'bloqueio',
            self::CancellationScheduled => 'cancelamento agendado',
            self::CancellationEffective => 'cancelamento efetivado',
            self::DowngradeApplied => 'plano menor aplicado',
            self::TrialEnding => 'fim do teste se aproximando',
            self::TrialEnded => 'fim do teste',
        };
    }
}
