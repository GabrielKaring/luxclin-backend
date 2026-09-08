<?php

declare(strict_types=1);

use App\Enums\Weekday;
use App\Models\Clinic;
use App\Models\ClinicBusinessHour;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

/**
 * Grade semanal (`clinic_business_hours`): uma linha por dia da semana.
 * Não confundir com a janela única de `clinics.opening_time`/`closing_time`,
 * coberta em ClinicBusinessHoursTest.
 */

/** Só a parte HH:MM de um valor `time` do Postgres, que volta como "HH:MM:SS". */
$hourAndMinute = fn (?string $time): ?string => $time === null ? null : substr($time, 0, 5);

/** @return array<int, ClinicBusinessHour> */
$scheduleOf = fn (Clinic $clinic): array => $clinic->businessHours()
    ->orderBy('weekday')
    ->get()
    ->all();

describe('Clínica — grade semanal semeada no nascimento', function () use ($hourAndMinute, $scheduleOf): void {
    it('nasce com os sete dias abertos na janela informada na criação', function () use ($hourAndMinute, $scheduleOf): void {
        // Nenhuma chamada ao repository aqui: a grade tem de vir junto da clínica.
        $clinic = Clinic::create([
            'name' => 'Clínica Janela Custom',
            'opening_time' => '07:30',
            'closing_time' => '19:45',
        ]);

        $schedule = $scheduleOf($clinic);

        expect($schedule)->toHaveCount(7);

        expect(array_map(fn (ClinicBusinessHour $hour): Weekday => $hour->weekday, $schedule))
            ->toBe([
                Weekday::Sunday,
                Weekday::Monday,
                Weekday::Tuesday,
                Weekday::Wednesday,
                Weekday::Thursday,
                Weekday::Friday,
                Weekday::Saturday,
            ]);

        foreach ($schedule as $hour) {
            expect($hour->is_open)->toBeTrue()
                ->and($hourAndMinute($hour->opening_time))->toBe('07:30')
                ->and($hourAndMinute($hour->closing_time))->toBe('19:45');
        }
    });

    it('semeia a janela default do banco quando a clínica é criada sem horários', function () use ($hourAndMinute, $scheduleOf): void {
        // Origem real do bug: o seeder cria a clínica sem informar horários, e o
        // valor da janela só existe no default da coluna. A grade tem de nascer
        // com 08:00/18:00 — nunca com horário vazio ou nulo.
        $clinic = Clinic::create(['name' => 'Clínica Sem Horário']);

        $schedule = $scheduleOf($clinic);

        expect($schedule)->toHaveCount(7);

        foreach ($schedule as $hour) {
            expect($hour->is_open)->toBeTrue()
                ->and($hourAndMinute($hour->opening_time))->toBe('08:00')
                ->and($hourAndMinute($hour->closing_time))->toBe('18:00');
        }
    });

    it('lê o dia da semana como enum Weekday, e não como inteiro cru', function (): void {
        $clinic = Clinic::factory()->create();

        $sunday = $clinic->businessHours()->where('weekday', Weekday::Sunday->value)->sole();
        $saturday = $clinic->businessHours()->where('weekday', Weekday::Saturday->value)->sole();

        expect($sunday->weekday)->toBeInstanceOf(Weekday::class)
            ->and($sunday->weekday)->toBe(Weekday::Sunday)
            ->and($saturday->weekday)->toBe(Weekday::Saturday);
    });

    it('mantém uma única grade quando a criação é idempotente via firstOrCreate', function (): void {
        $first = Clinic::firstOrCreate(
            ['email' => 'idempotente@luxclin.app.br'],
            ['name' => 'Clínica Idempotente'],
        );

        $second = Clinic::firstOrCreate(
            ['email' => 'idempotente@luxclin.app.br'],
            ['name' => 'Clínica Idempotente'],
        );

        expect($second->id)->toBe($first->id)
            ->and($first->businessHours()->count())->toBe(7);
    });
});

describe('Clínica — grades semanais isoladas por clínica', function () use ($hourAndMinute): void {
    it('cada clínica guarda os seus sete dias com a sua própria janela', function () use ($hourAndMinute): void {
        $manha = Clinic::factory()->create([
            'opening_time' => '06:00',
            'closing_time' => '12:00',
        ]);

        $noite = Clinic::factory()->create([
            'opening_time' => '14:00',
            'closing_time' => '22:00',
        ]);

        expect($manha->businessHours()->count())->toBe(7)
            ->and($noite->businessHours()->count())->toBe(7)
            ->and(ClinicBusinessHour::query()->count())->toBe(14);

        $mondayManha = $manha->businessHours()->where('weekday', Weekday::Monday->value)->sole();
        $mondayNoite = $noite->businessHours()->where('weekday', Weekday::Monday->value)->sole();

        expect($hourAndMinute($mondayManha->opening_time))->toBe('06:00')
            ->and($hourAndMinute($mondayManha->closing_time))->toBe('12:00')
            ->and($hourAndMinute($mondayNoite->opening_time))->toBe('14:00')
            ->and($hourAndMinute($mondayNoite->closing_time))->toBe('22:00');

        expect($manha->businessHours()->pluck('clinic_id')->unique()->all())->toBe([$manha->id])
            ->and($noite->businessHours()->pluck('clinic_id')->unique()->all())->toBe([$noite->id]);
    });
});

describe('Clínica — unicidade do dia na grade', function (): void {
    it('recusa um segundo registro para o mesmo dia da mesma clínica', function (): void {
        $clinic = Clinic::factory()->create();

        expect(fn (): ClinicBusinessHour => ClinicBusinessHour::create([
            'clinic_id' => $clinic->id,
            'weekday' => Weekday::Wednesday,
            'is_open' => false,
            'opening_time' => null,
            'closing_time' => null,
        ]))->toThrow(QueryException::class, 'clinic_business_hours_clinic_id_weekday_unique');
    });
});
