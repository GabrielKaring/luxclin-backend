<?php

declare(strict_types=1);

use App\Enums\Weekday;
use App\Models\Clinic;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Laravel\Passport\Passport;
use Spatie\Permission\PermissionRegistrar;
use Tests\Support\WeeklyScheduleFixtures;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    WeeklyScheduleFixtures::boot($this);

    $this->admin = User::factory()->create(['clinic_id' => $this->clinic->id, 'is_active' => true]);
    $this->admin->assignRole('admin');
});

/** Dia não atendido, como o contrato o representa: sem janela. */
function scheduleClosedDay(): array
{
    return ['is_open' => false, 'opening_time' => null, 'closing_time' => null];
}

/** Linha da grade de uma clínica lida direto do banco, sem escopo de tenant. */
function scheduleRow(string $clinicId, Weekday $weekday): ?object
{
    return DB::table('clinic_business_hours')
        ->where('clinic_id', $clinicId)
        ->where('weekday', $weekday->value)
        ->first();
}

// ─── GET — contrato da grade ─────────────────────────────────────────────────

describe('GET /api/v1/clinic/settings — grade semanal', function (): void {
    it('devolve exatamente sete dias, em ordem de 0 a 6, com os quatro campos do contrato', function (): void {
        Passport::actingAs($this->admin);

        $days = $this->getJson('/api/v1/clinic/settings')
            ->assertOk()
            ->assertJsonCount(7, 'data.business_hours')
            ->json('data.business_hours');

        expect(array_column($days, 'weekday'))->toBe([0, 1, 2, 3, 4, 5, 6]);

        foreach ($days as $day) {
            expect(array_keys($day))->toBe(['weekday', 'is_open', 'opening_time', 'closing_time'])
                ->and($day['is_open'])->toBeTrue()
                ->and($day['opening_time'])->toBe('08:00')
                ->and($day['closing_time'])->toBe('18:00');
        }
    });

    it('ordena a grade por dia mesmo quando ela foi gravada fora de ordem', function (): void {
        Passport::actingAs($this->admin);

        // Grade enviada de sábado para domingo, com janela distinta por dia,
        // para que a ordem da resposta não possa vir da ordem da escrita.
        $reversed = array_reverse(WeeklyScheduleFixtures::grid([
            0 => ['opening_time' => '07:00', 'closing_time' => '13:00'],
            6 => ['opening_time' => '09:00', 'closing_time' => '15:00'],
        ]));

        $this->putJson('/api/v1/clinic/settings', ['business_hours' => $reversed])->assertOk();

        $days = $this->getJson('/api/v1/clinic/settings')->assertOk()->json('data.business_hours');

        expect(array_column($days, 'weekday'))->toBe([0, 1, 2, 3, 4, 5, 6])
            ->and($days[0]['opening_time'])->toBe('07:00')
            ->and($days[6]['closing_time'])->toBe('15:00');
    });
});

// ─── PUT — gravação da grade ─────────────────────────────────────────────────

describe('PUT /api/v1/clinic/settings — grade semanal', function (): void {
    it('persiste a grade enviada e a reflete no GET seguinte', function (): void {
        Passport::actingAs($this->admin);

        $this->putJson('/api/v1/clinic/settings', [
            'business_hours' => WeeklyScheduleFixtures::grid([
                0 => scheduleClosedDay(),
                6 => ['opening_time' => '08:00', 'closing_time' => '12:00'],
            ]),
        ])
            ->assertOk()
            ->assertJsonPath('data.business_hours.0.is_open', false)
            ->assertJsonPath('data.business_hours.6.closing_time', '12:00');

        $this->getJson('/api/v1/clinic/settings')
            ->assertOk()
            ->assertJsonPath('data.business_hours.0.is_open', false)
            ->assertJsonPath('data.business_hours.0.opening_time', null)
            ->assertJsonPath('data.business_hours.1.opening_time', '08:00')
            ->assertJsonPath('data.business_hours.6.opening_time', '08:00')
            ->assertJsonPath('data.business_hours.6.closing_time', '12:00');
    });

    it('grava o dia fechado sem janela nenhuma, ainda que o payload traga horários', function (): void {
        Passport::actingAs($this->admin);

        // O front pode manter no formulário os horários do dia que acabou de ser
        // desmarcado; o dia fechado não pode guardar janela que não vale.
        $this->putJson('/api/v1/clinic/settings', [
            'business_hours' => WeeklyScheduleFixtures::grid([
                0 => ['is_open' => false, 'opening_time' => '08:00', 'closing_time' => '18:00'],
            ]),
        ])
            ->assertOk()
            ->assertJsonPath('data.business_hours.0.opening_time', null)
            ->assertJsonPath('data.business_hours.0.closing_time', null);

        $sunday = scheduleRow($this->clinic->id, Weekday::Sunday);

        expect($sunday->is_open)->toBeFalse()
            ->and($sunday->opening_time)->toBeNull()
            ->and($sunday->closing_time)->toBeNull();
    });

    it('grava a grade sem mexer na janela padrão guardada nas colunas da clínica', function (): void {
        Passport::actingAs($this->admin);

        $this->putJson('/api/v1/clinic/settings', [
            'business_hours' => WeeklyScheduleFixtures::grid([], '10:00', '16:00'),
        ])
            ->assertOk()
            ->assertJsonPath('data.business_hours.3.opening_time', '10:00');

        $this->assertDatabaseHas('clinics', [
            'id' => $this->clinic->id,
            'opening_time' => '08:00:00',
            'closing_time' => '18:00:00',
        ]);
    });
});

// ─── PUT — validação por dia ─────────────────────────────────────────

describe('PUT /api/v1/clinic/settings — validação da grade', function (): void {
    it('acusa fechamento igual à abertura na chave do dia, não na raiz', function (): void {
        Passport::actingAs($this->admin);

        $this->putJson('/api/v1/clinic/settings', [
            'business_hours' => WeeklyScheduleFixtures::grid([
                3 => ['opening_time' => '18:00', 'closing_time' => '18:00'],
            ]),
        ])
            ->assertUnprocessable()
            ->assertJsonPath('code', 'VALIDATION_ERROR')
            ->assertJsonValidationErrors('business_hours.3.closing_time', 'details')
            ->assertJsonMissingPath('details.closing_time')
            ->assertJsonMissingPath('details.business_hours');
    });

    it('compara a abertura do próprio dia, e não a do dia anterior', function (): void {
        Passport::actingAs($this->admin);

        // Dia 2 abre tarde e fecha tarde; dia 3 abre cedo e fecha cedo. Se a
        // regra olhasse a abertura errada, o dia 3 seria acusado sem motivo.
        $this->putJson('/api/v1/clinic/settings', [
            'business_hours' => WeeklyScheduleFixtures::grid([
                2 => ['opening_time' => '14:00', 'closing_time' => '20:00'],
                3 => ['opening_time' => '07:00', 'closing_time' => '11:00'],
            ]),
        ])->assertOk();
    });

    it('acusa abertura fora do passo de 30 minutos na chave do dia e do campo', function (): void {
        Passport::actingAs($this->admin);

        $this->putJson('/api/v1/clinic/settings', [
            'business_hours' => WeeklyScheduleFixtures::grid([
                2 => ['opening_time' => '08:15'],
            ]),
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('business_hours.2.opening_time', 'details')
            ->assertJsonMissingPath('details.business_hours.2.closing_time');
    });

    it('recusa os sete dias fechados na chave do array, com a mensagem exata', function (): void {
        Passport::actingAs($this->admin);

        $closed = WeeklyScheduleFixtures::grid(array_fill_keys(range(0, 6), scheduleClosedDay()));

        $this->putJson('/api/v1/clinic/settings', ['business_hours' => $closed])
            ->assertUnprocessable()
            ->assertJsonPath('code', 'VALIDATION_ERROR')
            ->assertJsonPath('details.business_hours', ['A clínica precisa atender em pelo menos um dia da semana.']);

        // Nada gravado: a grade original continua de pé.
        expect(scheduleRow($this->clinic->id, Weekday::Monday)->is_open)->toBeTrue();
    });

    it('aceita seis dias fechados desde que um continue atendido', function (): void {
        Passport::actingAs($this->admin);

        $overrides = array_fill_keys(range(0, 5), scheduleClosedDay());

        $this->putJson('/api/v1/clinic/settings', ['business_hours' => WeeklyScheduleFixtures::grid($overrides)])
            ->assertOk()
            ->assertJsonPath('data.business_hours.6.is_open', true)
            ->assertJsonPath('data.business_hours.0.is_open', false);
    });

    it('recusa grade com menos de sete dias', function (): void {
        Passport::actingAs($this->admin);

        $incomplete = array_slice(WeeklyScheduleFixtures::grid(), 0, 6);

        $this->putJson('/api/v1/clinic/settings', ['business_hours' => $incomplete])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('business_hours', 'details');

        // A grade de verdade não pode ter sido tocada parcialmente.
        expect(scheduleRow($this->clinic->id, Weekday::Saturday)->is_open)->toBeTrue();
    });

    it('recusa dia repetido na grade', function (): void {
        Passport::actingAs($this->admin);

        // Sete objetos, mas a segunda-feira aparece duas vezes e o sábado some.
        $grid = WeeklyScheduleFixtures::grid([6 => ['weekday' => 1]]);

        $this->putJson('/api/v1/clinic/settings', ['business_hours' => $grid])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('business_hours.1.weekday', 'details')
            ->assertJsonValidationErrors('business_hours.6.weekday', 'details');
    });

    it('recusa weekday fora de 0 a 6', function (int $weekday): void {
        Passport::actingAs($this->admin);

        $this->putJson('/api/v1/clinic/settings', [
            'business_hours' => WeeklyScheduleFixtures::grid([6 => ['weekday' => $weekday]]),
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('business_hours.6.weekday', 'details');
    })->with([7, -1]);

    it('exige a janela do dia atendido', function (): void {
        Passport::actingAs($this->admin);

        $this->putJson('/api/v1/clinic/settings', [
            'business_hours' => WeeklyScheduleFixtures::grid([
                4 => ['is_open' => true, 'opening_time' => null, 'closing_time' => null],
            ]),
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors([
                'business_hours.4.opening_time',
                'business_hours.4.closing_time',
            ], 'details');
    });

    it('recusa is_open ausente ou não booleano', function (): void {
        Passport::actingAs($this->admin);

        $grid = WeeklyScheduleFixtures::grid();
        unset($grid[2]['is_open']);
        $grid[3]['is_open'] = 'talvez';

        $this->putJson('/api/v1/clinic/settings', ['business_hours' => $grid])
            ->assertUnprocessable()
            ->assertJsonValidationErrors([
                'business_hours.2.is_open',
                'business_hours.3.is_open',
            ], 'details');
    });
});

// ─── PUT da grade reflete na disponibilidade ─────────────────────────

describe('PUT da grade reflete na disponibilidade', function (): void {
    it('fechar um dia pela grade zera a disponibilidade daquele dia', function (): void {
        Carbon::setTestNow('2026-08-04 12:00:00');

        Passport::actingAs($this->admin);

        $this->putJson('/api/v1/clinic/settings', [
            'business_hours' => WeeklyScheduleFixtures::grid([1 => scheduleClosedDay()]),
        ])->assertOk();

        Passport::actingAs($this->receptionist);

        $query = fn (string $date): string => '/api/v1/appointments/availability?'.http_build_query([
            'professional_id' => $this->professional->id,
            'procedure_id' => $this->procedure->id,
            'date' => $date,
        ]);

        // Segunda fechada não oferece nada; terça segue intacta.
        $this->getJson($query('2026-08-10'))->assertOk()->assertJsonPath('data', []);

        expect($this->getJson($query('2026-08-11'))->assertOk()->json('data'))->not->toBeEmpty();
    });
});

// ─── Clínica sem grade completa ──────────────────────────────────────────────

describe('clínica sem grade completa', function (): void {
    it('devolve o dia sem linha na grade como fechado', function (): void {
        WeeklyScheduleFixtures::removeWeekday($this->clinic, Weekday::Friday);

        Passport::actingAs($this->admin);

        $this->getJson('/api/v1/clinic/settings')
            ->assertOk()
            ->assertJsonCount(7, 'data.business_hours')
            ->assertJsonPath('data.business_hours.5.weekday', Weekday::Friday->value)
            ->assertJsonPath('data.business_hours.5.is_open', false)
            ->assertJsonPath('data.business_hours.5.opening_time', null)
            ->assertJsonPath('data.business_hours.4.is_open', true);

        expect(scheduleRow($this->clinic->id, Weekday::Friday))->toBeNull();
    });

    it('grava a primeira grade da clínica que não tem nenhuma', function (): void {
        foreach (Weekday::cases() as $weekday) {
            WeeklyScheduleFixtures::removeWeekday($this->clinic, $weekday);
        }

        Passport::actingAs($this->admin);

        $this->getJson('/api/v1/clinic/settings')
            ->assertOk()
            ->assertJsonCount(7, 'data.business_hours')
            ->assertJsonPath('data.business_hours.1.is_open', false);

        $this->putJson('/api/v1/clinic/settings', [
            'business_hours' => WeeklyScheduleFixtures::grid([Weekday::Sunday->value => scheduleClosedDay()]),
        ])
            ->assertOk()
            ->assertJsonPath('data.business_hours.0.is_open', false)
            ->assertJsonPath('data.business_hours.1.is_open', true)
            ->assertJsonPath('data.business_hours.1.opening_time', '08:00');

        expect(DB::table('clinic_business_hours')->where('clinic_id', $this->clinic->id)->count())->toBe(7)
            ->and(scheduleRow($this->clinic->id, Weekday::Wednesday)->is_open)->toBeTrue();
    });
});

// ─── Isolamento entre clínicas ───────────────────────────────────────────────

describe('isolamento entre clínicas na grade', function (): void {
    it('salvar a grade da clínica A não altera nem expõe a da clínica B', function (): void {
        $clinicB = Clinic::factory()->create(['opening_time' => '06:00', 'closing_time' => '12:00']);

        Passport::actingAs($this->admin);

        $this->putJson('/api/v1/clinic/settings', [
            'business_hours' => WeeklyScheduleFixtures::grid([0 => scheduleClosedDay()], '10:00', '16:00'),
        ])
            ->assertOk()
            ->assertJsonPath('data.id', $this->clinic->id)
            ->assertJsonCount(7, 'data.business_hours');

        // A clínica B nasceu com os sete dias abertos na própria janela e assim continua.
        $rowsB = DB::table('clinic_business_hours')->where('clinic_id', $clinicB->id)->get();

        expect($rowsB)->toHaveCount(7);

        foreach ($rowsB as $row) {
            expect($row->is_open)->toBeTrue()
                ->and($row->opening_time)->toBe('06:00:00')
                ->and($row->closing_time)->toBe('12:00:00');
        }

        // E a clínica A gravou a sua.
        expect(scheduleRow($this->clinic->id, Weekday::Monday)->opening_time)->toBe('10:00:00');
    });

    it('o admin da clínica B enxerga apenas a própria grade', function (): void {
        $clinicB = Clinic::factory()->create(['opening_time' => '06:00', 'closing_time' => '12:00']);

        app(PermissionRegistrar::class)->setPermissionsTeamId($clinicB->id);

        $adminB = User::factory()->create(['clinic_id' => $clinicB->id, 'is_active' => true]);
        $adminB->assignRole('admin');

        // A clínica A fecha o domingo; a B não pode sentir isso.
        WeeklyScheduleFixtures::close($this->clinic, Weekday::Sunday);

        Passport::actingAs($adminB);

        $this->getJson('/api/v1/clinic/settings')
            ->assertOk()
            ->assertJsonPath('data.id', $clinicB->id)
            ->assertJsonCount(7, 'data.business_hours')
            ->assertJsonPath('data.business_hours.0.is_open', true)
            ->assertJsonPath('data.business_hours.0.opening_time', '06:00');
    });
});
