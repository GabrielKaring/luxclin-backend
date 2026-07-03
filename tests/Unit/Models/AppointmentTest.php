<?php

declare(strict_types=1);

use App\Models\Appointment;
use App\Models\Clinic;
use App\Models\Commission;
use App\Models\Equipment;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;

describe('Appointment — helpers de status', function (): void {
    it('isCancellable/isCheckInable liberam apenas pending e confirmed', function (string $status, bool $editable): void {
        $appointment = new Appointment(['status' => $status]);

        expect($appointment->isCancellable())->toBe($editable)
            ->and($appointment->isCheckInable())->toBe($editable);
    })->with([
        'pending' => [Appointment::STATUS_PENDING, true],
        'confirmed' => [Appointment::STATUS_CONFIRMED, true],
        'in_progress' => [Appointment::STATUS_IN_PROGRESS, false],
        'completed' => [Appointment::STATUS_COMPLETED, false],
        'cancelled' => [Appointment::STATUS_CANCELLED, false],
        'no_show' => [Appointment::STATUS_NO_SHOW, false],
    ]);

    it('isCompleted só é verdadeiro no status completed', function (): void {
        expect((new Appointment(['status' => Appointment::STATUS_COMPLETED]))->isCompleted())->toBeTrue()
            ->and((new Appointment(['status' => Appointment::STATUS_PENDING]))->isCompleted())->toBeFalse();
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
});

describe('Appointment — relações', function (): void {
    it('expõe as relações Eloquent esperadas', function (): void {
        $appointment = new Appointment;

        expect($appointment->clinic())->toBeInstanceOf(BelongsTo::class)
            ->and($appointment->equipment())->toBeInstanceOf(BelongsTo::class)
            ->and($appointment->commission())->toBeInstanceOf(HasOne::class);

        expect($appointment->clinic()->getRelated())->toBeInstanceOf(Clinic::class)
            ->and($appointment->equipment()->getRelated())->toBeInstanceOf(Equipment::class)
            ->and($appointment->commission()->getRelated())->toBeInstanceOf(Commission::class);
    });
});
