<?php

declare(strict_types=1);

namespace App\Enums;

enum OperatorAlertType: string
{
    case TrialClinicRetained = 'trial_clinic_retained';

    public function title(): string
    {
        return match ($this) {
            self::TrialClinicRetained => 'Clínica com teste vencido retida sem destinatário para o aviso de eliminação',
        };
    }

    public function throttleMinutes(): int
    {
        return match ($this) {
            self::TrialClinicRetained => 20 * 60,
        };
    }
}
