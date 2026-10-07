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
    it('isCancellable/isCheckInable liberam apenas pending e confirmed', function (AppointmentStatus $status, bool $allowed): void {
        $appointment = new Appointment(['status' => $status]);

        expect($appointment->isCancellable())->toBe($allowed)
            ->and($appointment->isCheckInable())->toBe($allowed);
    })->with([
        'pending' => [AppointmentStatus::Pending, true],
        'confirmed' => [AppointmentStatus::Confirmed, true],
        'in_progress' => [AppointmentStatus::InProgress, false],
        'completed' => [AppointmentStatus::Completed, false],
        'cancelled' => [AppointmentStatus::Cancelled, false],
        'no_show' => [AppointmentStatus::NoShow, false],
    ]);

    it('isMissable libera apenas pending e confirmed', function (AppointmentStatus $status, bool $allowed): void {
        $appointment = new Appointment(['status' => $status]);

        expect($appointment->isMissable())->toBe($allowed);
    })->with([
        'pending' => [AppointmentStatus::Pending, true],
        'confirmed' => [AppointmentStatus::Confirmed, true],
        'in_progress' => [AppointmentStatus::InProgress, false],
        'completed' => [AppointmentStatus::Completed, false],
        'cancelled' => [AppointmentStatus::Cancelled, false],
        'no_show' => [AppointmentStatus::NoShow, false],
    ]);

    it('isCompleted só é verdadeiro no status completed', function (): void {
        expect((new Appointment(['status' => AppointmentStatus::Completed]))->isCompleted())->toBeTrue()
            ->and((new Appointment(['status' => AppointmentStatus::Pending]))->isCompleted())->toBeFalse();
    });
});

describe('Appointment — sobreposição de horário', function (): void {
    $make = function (string $start, string $end): Appointment {
        return new Appointment(['starts_at' => $start, 'ends_at' => $end]);
    };

    it('overlaps é verdadeiro quando os intervalos se cruzam', function () use ($make): void {
        $appointment = $make('2026-07-10 10:00:00', '2026-07-10 11:00:00');

        expect($appointment->overlaps(
            Carbon::parse('2026-07-10 10:30:00'),
            Carbon::parse('2026-07-10 11:30:00'),
        ))->toBeTrue();
    });

    it('overlaps é falso para intervalos adjacentes (semiaberto)', function () use ($make): void {
        $appointment = $make('2026-07-10 10:00:00', '2026-07-10 11:00:00');

        expect($appointment->overlaps(
            Carbon::parse('2026-07-10 11:00:00'),
            Carbon::parse('2026-07-10 12:00:00'),
        ))->toBeFalse();
    });

    it('overlaps aceita CarbonImmutable e enxerga o cruzamento', function () use ($make): void {
        $appointment = $make('2026-07-10 10:00:00', '2026-07-10 11:00:00');

        expect($appointment->overlaps(
            CarbonImmutable::parse('2026-07-10 10:30:00'),
            CarbonImmutable::parse('2026-07-10 11:30:00'),
        ))->toBeTrue();
    });

    it('overlaps com CarbonImmutable também trata o intervalo como semiaberto', function () use ($make): void {
        $appointment = $make('2026-07-10 10:00:00', '2026-07-10 11:00:00');

        expect($appointment->overlaps(
            CarbonImmutable::parse('2026-07-10 11:00:00'),
            CarbonImmutable::parse('2026-07-10 12:00:00'),
        ))->toBeFalse();
    });

    it('overlaps responde igual para Carbon mutável e CarbonImmutable', function (string $start, string $end, bool $expected) use ($make): void {
        $appointment = $make('2026-07-10 10:00:00', '2026-07-10 11:00:00');

        expect($appointment->overlaps(CarbonImmutable::parse($start), CarbonImmutable::parse($end)))->toBe($expected)
            ->and($appointment->overlaps(Carbon::parse($start), Carbon::parse($end)))->toBe($expected);
    })->with([
        'cruzamento parcial' => ['2026-07-10 10:30:00', '2026-07-10 11:30:00', true],
        'intervalo contido' => ['2026-07-10 10:10:00', '2026-07-10 10:20:00', true],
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
