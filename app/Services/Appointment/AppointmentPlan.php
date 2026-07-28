<?php

declare(strict_types=1);

namespace App\Services\Appointment;

use App\Models\Clinic;
use App\Models\Procedure;
use Illuminate\Support\Carbon;

/**
 * O que sobra depois das validações comuns a marcar e reagendar: a clínica
 * resolvida, o procedimento ativo e o intervalo já normalizado em UTC.
 */
final readonly class AppointmentPlan
{
    public function __construct(
        public Clinic $clinic,
        public Procedure $procedure,
        public Carbon $startsAt,
        public Carbon $endsAt,
    ) {}
}
