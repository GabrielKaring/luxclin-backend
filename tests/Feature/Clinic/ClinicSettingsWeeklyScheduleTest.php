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

    $this->owner = User::factory()->create(['clinic_id' => $this->clinic->id, 'is_active' => true]);
    $this->owner->assignRole('owner');

    $this->professionalUser = User::factory()->create(['clinic_id' => $this->clinic->id, 'is_active' => true]);
    $this->professionalUser->assignRole('professional');
});

/**
 * Grade completa dos sete dias, aberta na janela informada, com os ajustes
 * aplicados por índice de `weekday`.
 *
 * @param  array<int, array<string, mixed>>  $overrides
 * @return list<array<string, mixed>>
 */
function scheduleGrid(array $overrides = [], string $opening = '08:00', string $closing = '18:00'): array
{
    $grid = array_map(fn (Weekday $day): array => [
        'weekday' => $day->value,
        'is_open' => true,
        'opening_time' => $opening,
        'closing_time' => $closing,
    ], Weekday::cases());

    foreach ($overrides as $weekday => $override) {
        $grid[$weekday] = array_merge($grid[$weekday], $override);
    }

    return array_values($grid);
}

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

    it('mantém os campos legados ao lado da grade', function (): void {
        Passport::actingAs($this->admin);

        $this->getJson('/api/v1/clinic/settings')
            ->assertOk()
            ->assertJsonPath('data.timezone', 'America/Sao_Paulo')
            ->assertJsonPath('data.opening_time', '08:00')
            ->assertJsonPath('data.closing_time', '18:00')
            ->assertJsonCount(7, 'data.business_hours');
    });

    it('devolve o dia não atendido com is_open falso e janela nula', function (): void {
        WeeklyScheduleFixtures::close($this->clinic, Weekday::Sunday);

        Passport::actingAs($this->admin);

        $this->getJson('/api/v1/clinic/settings')
            ->assertOk()
            ->assertJsonPath('data.business_hours.0.weekday', 0)
            ->assertJsonPath('data.business_hours.0.is_open', false)
            ->assertJsonPath('data.business_hours.0.opening_time', null)
            ->assertJsonPath('data.business_hours.0.closing_time', null)
            ->assertJsonPath('data.business_hours.1.is_open', true);
    });

    it('ordena a grade por dia mesmo quando ela foi gravada fora de ordem', function (): void {
        Passport::actingAs($this->admin);

        // Grade enviada de sábado para domingo, com janela distinta por dia,
        // para que a ordem da resposta não possa vir da ordem da escrita.
        $reversed = array_reverse(scheduleGrid([
            0 => ['opening_time' => '07:00', 'closing_time' => '13:00'],
            6 => ['opening_time' => '09:00', 'closing_time' => '15:00'],
        ]));

        $this->putJson('/api/v1/clinic/settings', ['business_hours' => $reversed])->assertOk();

        $days = $this->getJson('/api/v1/clinic/settings')->assertOk()->json('data.business_hours');

        expect(array_column($days, 'weekday'))->toBe([0, 1, 2, 3, 4, 5, 6])
            ->and($days[0]['opening_time'])->toBe('07:00')
            ->and($days[6]['closing_time'])->toBe('15:00');
    });

    it('entrega a grade dos sete dias à recepcionista e exige autenticação de quem não tem token', function (): void {
        $this->getJson('/api/v1/clinic/settings')
            ->assertUnauthorized()
            ->assertJsonPath('code', 'UNAUTHENTICATED');

        Passport::actingAs($this->receptionist);

        $days = $this->getJson('/api/v1/clinic/settings')
            ->assertOk()
            ->assertJsonCount(7, 'data.business_hours')
            ->json('data.business_hours');

        expect(array_column($days, 'weekday'))->toBe([0, 1, 2, 3, 4, 5, 6]);
    });
});

// ─── PUT — gravação da grade ─────────────────────────────────────────────────

describe('PUT /api/v1/clinic/settings — grade semanal', function (): void {
    it('persiste a grade enviada e a reflete no GET seguinte', function (): void {
        Passport::actingAs($this->admin);

        $this->putJson('/api/v1/clinic/settings', [
            'business_hours' => scheduleGrid([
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
            'business_hours' => scheduleGrid([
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

    it('aceita a grade sozinha, sem o par legado, e não mexe nas colunas da clínica', function (): void {
        Passport::actingAs($this->admin);

        $this->putJson('/api/v1/clinic/settings', [
            'business_hours' => scheduleGrid([], '10:00', '16:00'),
        ])
            ->assertOk()
            ->assertJsonPath('data.opening_time', '08:00')
            ->assertJsonPath('data.closing_time', '18:00')
            ->assertJsonPath('data.business_hours.3.opening_time', '10:00');

        $this->assertDatabaseHas('clinics', [
            'id' => $this->clinic->id,
            'opening_time' => '08:00:00',
            'closing_time' => '18:00:00',
        ]);
    });

    it('owner também salva a grade', function (): void {
        Passport::actingAs($this->owner);

        $this->putJson('/api/v1/clinic/settings', [
            'business_hours' => scheduleGrid([0 => scheduleClosedDay()]),
        ])
            ->assertOk()
            ->assertJsonPath('data.business_hours.0.is_open', false);
    });

    it('com a grade e o par legado no mesmo corpo, a grade manda e o legado só atualiza a clínica', function (): void {
        Passport::actingAs($this->admin);

        $this->putJson('/api/v1/clinic/settings', [
            'opening_time' => '09:00',
            'closing_time' => '19:00',
            'business_hours' => scheduleGrid([0 => scheduleClosedDay()], '07:00', '13:00'),
        ])
            ->assertOk()
            ->assertJsonPath('data.opening_time', '09:00')
            ->assertJsonPath('data.closing_time', '19:00')
            ->assertJsonPath('data.business_hours.0.is_open', false)
            ->assertJsonPath('data.business_hours.1.opening_time', '07:00')
            ->assertJsonPath('data.business_hours.1.closing_time', '13:00');

        $this->assertDatabaseHas('clinics', [
            'id' => $this->clinic->id,
            'opening_time' => '09:00:00',
            'closing_time' => '19:00:00',
        ]);

        // O legado não pode ter sobrescrito a janela por dia que a grade fixou.
        expect(scheduleRow($this->clinic->id, Weekday::Monday)->opening_time)->toBe('07:00:00');
    });
});

// ─── PUT — validação por dia ─────────────────────────────────────────

describe('PUT /api/v1/clinic/settings — validação da grade', function (): void {
    it('acusa fechamento igual à abertura na chave do dia, não na raiz', function (): void {
        Passport::actingAs($this->admin);

        $this->putJson('/api/v1/clinic/settings', [
            'business_hours' => scheduleGrid([
                3 => ['opening_time' => '18:00', 'closing_time' => '18:00'],
            ]),
        ])
            ->assertUnprocessable()
            ->assertJsonPath('code', 'VALIDATION_ERROR')
            ->assertJsonValidationErrors('business_hours.3.closing_time', 'details')
            ->assertJsonMissingPath('details.closing_time')
            ->assertJsonMissingPath('details.business_hours');
    });

    it('acusa fechamento anterior à abertura na chave do dia', function (): void {
        Passport::actingAs($this->admin);

        $this->putJson('/api/v1/clinic/settings', [
            'business_hours' => scheduleGrid([
                5 => ['opening_time' => '18:00', 'closing_time' => '09:00'],
            ]),
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('business_hours.5.closing_time', 'details');
    });

    it('compara a abertura do próprio dia, e não a do dia anterior', function (): void {
        Passport::actingAs($this->admin);

        // Dia 2 abre tarde e fecha tarde; dia 3 abre cedo e fecha cedo. Se a
        // regra olhasse a abertura errada, o dia 3 seria acusado sem motivo.
        $this->putJson('/api/v1/clinic/settings', [
            'business_hours' => scheduleGrid([
                2 => ['opening_time' => '14:00', 'closing_time' => '20:00'],
                3 => ['opening_time' => '07:00', 'closing_time' => '11:00'],
            ]),
        ])->assertOk();
    });

    it('acusa abertura fora do passo de 30 minutos na chave do dia e do campo', function (): void {
        Passport::actingAs($this->admin);

        $this->putJson('/api/v1/clinic/settings', [
            'business_hours' => scheduleGrid([
                2 => ['opening_time' => '08:15'],
            ]),
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('business_hours.2.opening_time', 'details')
            ->assertJsonMissingPath('details.business_hours.2.closing_time');
    });

    it('acusa fechamento fora do passo de 30 minutos na chave do dia e do campo', function (): void {
        Passport::actingAs($this->admin);

        $this->putJson('/api/v1/clinic/settings', [
            'business_hours' => scheduleGrid([
                5 => ['closing_time' => '17:45'],
            ]),
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('business_hours.5.closing_time', 'details')
            ->assertJsonMissingPath('details.business_hours.5.opening_time');
    });

    it('recusa os sete dias fechados na chave do array, com a mensagem exata', function (): void {
        Passport::actingAs($this->admin);

        $closed = scheduleGrid(array_fill_keys(range(0, 6), scheduleClosedDay()));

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

        $this->putJson('/api/v1/clinic/settings', ['business_hours' => scheduleGrid($overrides)])
            ->assertOk()
            ->assertJsonPath('data.business_hours.6.is_open', true)
            ->assertJsonPath('data.business_hours.0.is_open', false);
    });

    it('recusa grade com menos de sete dias', function (): void {
        Passport::actingAs($this->admin);

        $incomplete = array_slice(scheduleGrid(), 0, 6);

        $this->putJson('/api/v1/clinic/settings', ['business_hours' => $incomplete])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('business_hours', 'details');

        // A grade de verdade não pode ter sido tocada parcialmente.
        expect(scheduleRow($this->clinic->id, Weekday::Saturday)->is_open)->toBeTrue();
    });

    it('recusa grade com mais de sete dias', function (): void {
        Passport::actingAs($this->admin);

        $grid = scheduleGrid();
        $grid[] = ['weekday' => 6, 'is_open' => true, 'opening_time' => '08:00', 'closing_time' => '18:00'];

        $this->putJson('/api/v1/clinic/settings', ['business_hours' => $grid])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('business_hours', 'details');
    });

    it('recusa dia repetido na grade', function (): void {
        Passport::actingAs($this->admin);

        // Sete objetos, mas a segunda-feira aparece duas vezes e o sábado some.
        $grid = scheduleGrid([6 => ['weekday' => 1]]);

        $this->putJson('/api/v1/clinic/settings', ['business_hours' => $grid])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('business_hours.1.weekday', 'details')
            ->assertJsonValidationErrors('business_hours.6.weekday', 'details');
    });

    it('recusa weekday fora de 0 a 6', function (int $weekday): void {
        Passport::actingAs($this->admin);

        $this->putJson('/api/v1/clinic/settings', [
            'business_hours' => scheduleGrid([6 => ['weekday' => $weekday]]),
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('business_hours.6.weekday', 'details');
    })->with([7, -1, 70]);

    it('exige a janela do dia atendido', function (): void {
        Passport::actingAs($this->admin);

        $this->putJson('/api/v1/clinic/settings', [
            'business_hours' => scheduleGrid([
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

        $grid = scheduleGrid();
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

// ─── PUT legado — a tela antiga continua mudando o funcionamento ─────

describe('PUT legado propaga para a grade', function (): void {
    it('leva a janela editada na tela antiga para os dias atendidos, preservando o is_open', function (): void {
        WeeklyScheduleFixtures::close($this->clinic, Weekday::Sunday, Weekday::Saturday);

        Passport::actingAs($this->admin);

        $days = $this->putJson('/api/v1/clinic/settings', [
            'opening_time' => '09:00',
            'closing_time' => '17:00',
        ])
            ->assertOk()
            ->assertJsonPath('data.opening_time', '09:00')
            ->json('data.business_hours');

        foreach (range(1, 5) as $weekday) {
            expect($days[$weekday]['is_open'])->toBeTrue()
                ->and($days[$weekday]['opening_time'])->toBe('09:00')
                ->and($days[$weekday]['closing_time'])->toBe('17:00');
        }

        // Dia fechado continua fechado e sem janela — janela em dia que não
        // atende seria dado morto convidando leitura errada.
        foreach ([0, 6] as $weekday) {
            expect($days[$weekday]['is_open'])->toBeFalse()
                ->and($days[$weekday]['opening_time'])->toBeNull()
                ->and($days[$weekday]['closing_time'])->toBeNull();
        }

        $sunday = scheduleRow($this->clinic->id, Weekday::Sunday);

        expect($sunday->opening_time)->toBeNull()
            ->and($sunday->closing_time)->toBeNull();
    });

    it('reflete na disponibilidade: a grade oferecida obedece à janela salva na tela antiga', function (): void {
        Carbon::setTestNow('2026-08-04 12:00:00');

        Passport::actingAs($this->admin);

        $this->putJson('/api/v1/clinic/settings', [
            'opening_time' => '09:00',
            'closing_time' => '17:00',
        ])->assertOk();

        Passport::actingAs($this->receptionist);

        // Segunda-feira, dia atendido: procedimento de 60 min começa na abertura
        // nova e o último início termina exatamente no fechamento novo.
        $slots = $this->getJson('/api/v1/appointments/availability?'.http_build_query([
            'professional_id' => $this->professional->id,
            'procedure_id' => $this->procedure->id,
            'date' => '2026-08-10',
        ]))->assertOk()->json('data');

        expect($slots[0])->toBe('2026-08-10T12:00:00.000000Z')
            ->and(end($slots))->toBe('2026-08-10T19:00:00.000000Z')
            ->and($slots)->not->toContain('2026-08-10T11:00:00.000000Z')
            ->and($slots)->not->toContain('2026-08-10T19:30:00.000000Z');
    });

    it('fechar um dia pela grade zera a disponibilidade daquele dia', function (): void {
        Carbon::setTestNow('2026-08-04 12:00:00');

        Passport::actingAs($this->admin);

        $this->putJson('/api/v1/clinic/settings', [
            'business_hours' => scheduleGrid([1 => scheduleClosedDay()]),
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
            'business_hours' => scheduleGrid([Weekday::Sunday->value => scheduleClosedDay()]),
        ])
            ->assertOk()
            ->assertJsonPath('data.business_hours.0.is_open', false)
            ->assertJsonPath('data.business_hours.1.is_open', true)
            ->assertJsonPath('data.business_hours.1.opening_time', '08:00');

        expect(DB::table('clinic_business_hours')->where('clinic_id', $this->clinic->id)->count())->toBe(7)
            ->and(scheduleRow($this->clinic->id, Weekday::Wednesday)->is_open)->toBeTrue();
    });

    it('completa a linha que falta ao salvar a grade', function (): void {
        WeeklyScheduleFixtures::removeWeekday($this->clinic, Weekday::Wednesday);

        Passport::actingAs($this->admin);

        $this->putJson('/api/v1/clinic/settings', ['business_hours' => scheduleGrid()])
            ->assertOk()
            ->assertJsonPath('data.business_hours.3.is_open', true);

        expect(scheduleRow($this->clinic->id, Weekday::Wednesday))->not->toBeNull();
    });
});

// ─── Isolamento entre clínicas ───────────────────────────────────────────────

describe('isolamento entre clínicas na grade', function (): void {
    it('salvar a grade da clínica A não altera nem expõe a da clínica B', function (): void {
        $clinicB = Clinic::factory()->create(['opening_time' => '06:00', 'closing_time' => '12:00']);

        Passport::actingAs($this->admin);

        $this->putJson('/api/v1/clinic/settings', [
            'business_hours' => scheduleGrid([0 => scheduleClosedDay()], '10:00', '16:00'),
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

// ─── Gating de papel no PUT da grade ─────────────────────────────────────────

describe('gating de papel no PUT da grade', function (): void {
    it('recusa a recepcionista com 403 FORBIDDEN e não grava nada', function (): void {
        Passport::actingAs($this->receptionist);

        $this->putJson('/api/v1/clinic/settings', [
            'business_hours' => scheduleGrid([0 => scheduleClosedDay()]),
        ])
            ->assertForbidden()
            ->assertJsonPath('error', true)
            ->assertJsonPath('code', 'FORBIDDEN')
            ->assertJsonPath('message', 'Acesso negado.');

        expect(scheduleRow($this->clinic->id, Weekday::Sunday)->is_open)->toBeTrue();
    });

    it('recusa o profissional com 403 FORBIDDEN', function (): void {
        Passport::actingAs($this->professionalUser);

        $this->putJson('/api/v1/clinic/settings', [
            'business_hours' => scheduleGrid([0 => scheduleClosedDay()]),
        ])
            ->assertForbidden()
            ->assertJsonPath('code', 'FORBIDDEN');
    });

    it('recusa quem não está autenticado com 401', function (): void {
        $this->putJson('/api/v1/clinic/settings', [
            'business_hours' => scheduleGrid([0 => scheduleClosedDay()]),
        ])
            ->assertUnauthorized()
            ->assertJsonPath('code', 'UNAUTHENTICATED');
    });
});
