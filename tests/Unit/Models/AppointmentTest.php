<?php

declare(strict_types=1);

use App\Enums\AppointmentStatus;
use App\Models\Appointment;
use App\Models\Clinic;
use App\Models\Commission;
use App\Models\Equipment;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;

describe('Appointment — helpers de status', function (): void {
    it('delega ao status a liberação de cancelamento, check-in e falta, e só reconhece como concluído o status completed', function (): void {
        $confirmed = new Appointment(['status' => AppointmentStatus::Confirmed]);
        $completed = new Appointment(['status' => AppointmentStatus::Completed]);

        expect($confirmed->isCancellable())->toBeTrue()
            ->and($confirmed->isCheckInable())->toBeTrue()
            ->and($confirmed->isMissable())->toBeTrue()
            ->and($confirmed->isCompleted())->toBeFalse()
            ->and($completed->isCancellable())->toBeFalse()
            ->and($completed->isCheckInable())->toBeFalse()
            ->and($completed->isMissable())->toBeFalse()
            ->and($completed->isCompleted())->toBeTrue();
    });
});

describe('Appointment — sobreposição de horário', function (): void {
    $make = function (string $start, string $end): Appointment {
        return new Appointment(['starts_at' => $start, 'ends_at' => $end]);
    };

    it('overlaps trata o intervalo como semiaberto e responde igual para Carbon mutável e CarbonImmutable', function (string $start, string $end, bool $expected) use ($make): void {
        $appointment = $make('2026-07-10 10:00:00', '2026-07-10 11:00:00');

        expect($appointment->overlaps(CarbonImmutable::parse($start), CarbonImmutable::parse($end)))->toBe($expected)
            ->and($appointment->overlaps(Carbon::parse($start), Carbon::parse($end)))->toBe($expected);
    })->with([
        'cruzamento parcial' => ['2026-07-10 10:30:00', '2026-07-10 11:30:00', true],
        'termina no início' => ['2026-07-10 09:00:00', '2026-07-10 10:00:00', false],
        'começa no fim' => ['2026-07-10 11:00:00', '2026-07-10 12:00:00', false],
    ]);
});

describe('Appointment — relações', function (): void {
    it('expõe as relações Eloquent esperadas', function (): void {
        $appointment = new Appointment;

        expect($appointment->clinic())->toBeInstanceOf(BelongsTo::class)
            ->and($appointment->equipment())->toBeInstanceOf(BelongsToMany::class)
            ->and($appointment->commission())->toBeInstanceOf(HasOne::class);

        expect($appointment->clinic()->getRelated())->toBeInstanceOf(Clinic::class)
            ->and($appointment->equipment()->getRelated())->toBeInstanceOf(Equipment::class)
            ->and($appointment->commission()->getRelated())->toBeInstanceOf(Commission::class);
    });
});
