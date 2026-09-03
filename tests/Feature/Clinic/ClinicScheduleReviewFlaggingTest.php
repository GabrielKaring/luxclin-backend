<?php

declare(strict_types=1);

use App\Enums\AppointmentStatus;
use App\Enums\Weekday;
use App\Models\Appointment;
use App\Models\Clinic;
use App\Models\User;
use App\Services\Appointment\AppointmentTimeRules;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Illuminate\Validation\ValidationException;
use Laravel\Passport\Passport;
use Tests\Support\WeeklyScheduleFixtures;
use Tests\TestCase;

uses(RefreshDatabase::class);

/**
 * Mudar o funcionamento deixa na agenda agendamentos que a clínica não pode
 * mais atender: tanto fechar o dia quanto encurtar a janela daquele dia. Quem
 * cabia na grade anterior e não cabe na nova volta a pendente com o motivo
 * gravado, a resposta do PUT diz quantos foram por dia, e só o realinhamento
 * com o cliente — remarcar ou confirmar — encerra o aviso.
 *
 * Referência de tempo: quarta-feira 2026-08-05, 12:00 UTC (09:00 em São Paulo).
 * Na semana, 2026-08-03 é segunda passada, 2026-08-07 sexta, 2026-08-08 sábado,
 * 2026-08-09 domingo e 2026-08-10 a segunda seguinte.
 */
beforeEach(function (): void {
    Carbon::setTestNow('2026-08-05 12:00:00');

    WeeklyScheduleFixtures::boot($this);

    $this->admin = User::factory()->create(['clinic_id' => $this->clinic->id, 'is_active' => true]);
    $this->admin->assignRole('admin');

    $this->client->assignRole('client');
});

/**
 * Grade completa dos sete dias, com os dias informados fechados e os demais
 * abertos em 08:00–18:00, salvo quem receber janela própria em `$windows`.
 *
 * A janela por dia existe porque encurtar sem querer o dia de um agendamento é
 * mudança de funcionamento como outra qualquer: um caso que só quer fechar um
 * dia precisa dizer, no payload, que os outros ficaram como estavam.
 *
 * @param  list<Weekday>  $closed
 * @param  array<int, array{0: string, 1: string}>  $windows  janela por dia da semana
 * @return list<array<string, mixed>>
 */
function reviewGrid(array $closed = [], array $windows = []): array
{
    return array_map(
        function (Weekday $day) use ($closed, $windows): array {
            if (in_array($day, $closed, true)) {
                return ['weekday' => $day->value, 'is_open' => false, 'opening_time' => null, 'closing_time' => null];
            }

            [$opening, $closing] = $windows[$day->value] ?? ['08:00', '18:00'];

            return ['weekday' => $day->value, 'is_open' => true, 'opening_time' => $opening, 'closing_time' => $closing];
        },
        Weekday::cases(),
    );
}

/**
 * Salva a grade como admin, fechando os dias informados.
 *
 * @param  list<Weekday>  $closed
 * @param  array<int, array{0: string, 1: string}>  $windows
 */
function putReviewSchedule(array $closed = [], array $windows = []): TestResponse
{
    /** @var TestCase $test */
    $test = test();

    Passport::actingAs($test->admin);

    return $test->putJson('/api/v1/clinic/settings', ['business_hours' => reviewGrid($closed, $windows)]);
}

/**
 * Agendamento da clínica do teste no horário local informado.
 *
 * @param  array<string, mixed>  $overrides
 */
function reviewAppointmentAt(string $localDateTime, AppointmentStatus $status = AppointmentStatus::Pending, array $overrides = []): Appointment
{
    /** @var TestCase $test */
    $test = test();

    $startsAt = Carbon::parse($localDateTime, $test->clinic->timezone)->utc();

    return Appointment::factory()->create(array_merge([
        'clinic_id' => $test->clinic->id,
        'client_id' => $test->client->id,
        'professional_id' => $test->professional->id,
        'procedure_id' => $test->procedure->id,
        'room_id' => $test->room->id,
        'equipment_id' => null,
        'starts_at' => $startsAt,
        'ends_at' => $startsAt->copy()->addHour(),
        'status' => $status,
        'notes' => null,
    ], $overrides));
}

/** Linha crua do agendamento, sem o escopo de tenant, para ver o que ficou gravado. */
function reviewRow(Appointment $appointment): object
{
    return DB::table('appointments')->where('id', $appointment->id)->first();
}

/** PUT do agendamento como recepcionista, com o payload completo. */
function putReviewAppointment(Appointment $appointment, array $overrides = []): TestResponse
{
    /** @var TestCase $test */
    $test = test();

    Passport::actingAs($test->receptionist);

    return $test->putJson("/api/v1/appointments/{$appointment->id}", array_merge([
        'professional_id' => $test->professional->id,
        'procedure_id' => $test->procedure->id,
        'room_id' => $test->room->id,
        'starts_at' => $appointment->starts_at->copy()->setTimezone($test->clinic->timezone)->format('Y-m-d\TH:i:s'),
    ], $overrides));
}

/**
 * Mensagem com que o motor de datas recusa o horário pedido em um dia não
 * atendido.
 *
 * A recusa é exercitada direto no `AppointmentTimeRules` para varrer muitas
 * datas sem montar um agendamento e uma requisição para cada uma.
 */
function closedDayMessageFor(Clinic $clinic, string $localDateTime): string
{
    $startsAt = Carbon::parse($localDateTime, $clinic->timezone)->utc();

    try {
        app(AppointmentTimeRules::class)
            ->assertWithinBusinessHours($clinic, $startsAt, $startsAt->copy()->addHour());
    } catch (ValidationException $e) {
        return $e->errors()['starts_at'][0];
    }

    throw new RuntimeException("Horário aceito onde se esperava recusa de dia fechado: {$localDateTime}.");
}

const MONDAY_REASON = 'A clínica deixou de atender às segundas-feiras. Combine um novo horário com o cliente.';

const SATURDAY_SHORTENED_REASON = 'A clínica encurtou o atendimento aos sábados e este horário ficou de fora. Combine um novo horário com o cliente.';

// ─── quem é marcado ao fechar um dia ─────────────────────────────────

describe('marcação ao fechar um dia', function (): void {
    it('rebaixa a pendente e grava o motivo no agendamento futuro que estava confirmado', function (): void {
        $appointment = reviewAppointmentAt('2026-08-10 09:00', AppointmentStatus::Confirmed);

        putReviewSchedule([Weekday::Monday])->assertOk();

        $row = reviewRow($appointment);

        expect($row->status)->toBe(AppointmentStatus::Pending->value)
            ->and($row->review_reason)->toBe(MONDAY_REASON);
    });

    it('marca também o agendamento futuro que já estava pendente', function (): void {
        $appointment = reviewAppointmentAt('2026-08-10 09:00');

        putReviewSchedule([Weekday::Monday])->assertOk();

        expect(reviewRow($appointment)->review_reason)->toBe(MONDAY_REASON);
    });

    it('não toca no agendamento passado do mesmo dia da semana', function (): void {
        // Segunda-feira anterior à referência: é histórico, não se reescreve.
        $past = reviewAppointmentAt('2026-08-03 09:00', AppointmentStatus::Confirmed);

        putReviewSchedule([Weekday::Monday])
            ->assertOk()
            ->assertJsonPath('data.flagged_for_review', []);

        $row = reviewRow($past);

        expect($row->status)->toBe(AppointmentStatus::Confirmed->value)
            ->and($row->review_reason)->toBeNull();
    });

    it('não toca no agendamento futuro em estado terminal', function (AppointmentStatus $status): void {
        $appointment = reviewAppointmentAt('2026-08-10 09:00', $status);

        putReviewSchedule([Weekday::Monday])
            ->assertOk()
            ->assertJsonPath('data.flagged_for_review', []);

        $row = reviewRow($appointment);

        expect($row->status)->toBe($status->value)
            ->and($row->review_reason)->toBeNull();
    })->with([
        AppointmentStatus::InProgress,
        AppointmentStatus::Completed,
        AppointmentStatus::Cancelled,
        AppointmentStatus::NoShow,
    ]);

    it('não toca no agendamento de outro dia da semana', function (): void {
        // Terça-feira seguinte, com a terça continuando atendida.
        $tuesday = reviewAppointmentAt('2026-08-11 09:00', AppointmentStatus::Confirmed);

        putReviewSchedule([Weekday::Monday])->assertOk();

        $row = reviewRow($tuesday);

        expect($row->status)->toBe(AppointmentStatus::Confirmed->value)
            ->and($row->review_reason)->toBeNull();
    });

    it('corta pelo instante, e não pelo dia do calendário', function (): void {
        // Referência: quarta 2026-08-05, 09:00 local. Os dois agendamentos são
        // da mesma quarta; só o da tarde ainda pode ser realinhado.
        $earlier = reviewAppointmentAt('2026-08-05 08:00', AppointmentStatus::Confirmed);
        $later = reviewAppointmentAt('2026-08-05 14:00', AppointmentStatus::Confirmed);

        putReviewSchedule([Weekday::Wednesday])
            ->assertOk()
            ->assertJsonPath('data.flagged_for_review', [['weekday' => 3, 'count' => 1]]);

        expect(reviewRow($earlier)->review_reason)->toBeNull()
            ->and(reviewRow($earlier)->status)->toBe(AppointmentStatus::Confirmed->value)
            ->and(reviewRow($later)->review_reason)->not->toBeNull();
    });

    it('nomeia o dia no motivo conforme o gênero do dia da semana', function (): void {
        // Domingo 2026-08-09: o rótulo recorrente é "aos domingos", não "às".
        $sunday = reviewAppointmentAt('2026-08-09 09:00');

        putReviewSchedule([Weekday::Sunday])->assertOk();

        expect(reviewRow($sunday)->review_reason)
            ->toBe('A clínica deixou de atender aos domingos. Combine um novo horário com o cliente.');
    });
});

// ─── o dia da semana é o da clínica, não o do UTC ────────────────────

describe('dia da semana lido no fuso da clínica', function (): void {
    it('marca as 22h de sexta ao fechar a sexta, ainda que o instante seja sábado em UTC', function (): void {
        WeeklyScheduleFixtures::open($this->clinic, Weekday::Friday, '08:00', '23:00');

        // 2026-08-07 22:00 em São Paulo = 2026-08-08 01:00 em UTC.
        $friday = reviewAppointmentAt('2026-08-07 22:00', AppointmentStatus::Confirmed);

        expect($friday->starts_at->utc()->format('Y-m-d H:i'))->toBe('2026-08-08 01:00');

        putReviewSchedule([Weekday::Friday])
            ->assertOk()
            ->assertJsonPath('data.flagged_for_review', [['weekday' => 5, 'count' => 1]]);

        $row = reviewRow($friday);

        expect($row->status)->toBe(AppointmentStatus::Pending->value)
            ->and($row->review_reason)
            ->toBe('A clínica deixou de atender às sextas-feiras. Combine um novo horário com o cliente.');
    });

    it('não marca as 22h de sexta ao fechar o sábado', function (): void {
        WeeklyScheduleFixtures::open($this->clinic, Weekday::Friday, '08:00', '23:00');

        $friday = reviewAppointmentAt('2026-08-07 22:00', AppointmentStatus::Confirmed);

        // A sexta é salva com a janela que já tinha: o salvamento fecha o
        // sábado e nada mais.
        putReviewSchedule([Weekday::Saturday], [Weekday::Friday->value => ['08:00', '23:00']])
            ->assertOk()
            ->assertJsonPath('data.flagged_for_review', []);

        $row = reviewRow($friday);

        expect($row->status)->toBe(AppointmentStatus::Confirmed->value)
            ->and($row->review_reason)->toBeNull();
    });
});

// ─── só a transição de aberto para fechado marca ─────────────────────

describe('salvar de novo o dia já fechado', function (): void {
    it('não remarca quem a recepção acabou de confirmar', function (): void {
        $appointment = reviewAppointmentAt('2026-08-10 09:00', AppointmentStatus::Confirmed);

        putReviewSchedule([Weekday::Monday])
            ->assertOk()
            ->assertJsonPath('data.flagged_for_review', [['weekday' => 1, 'count' => 1]]);

        // A recepção liga, o cliente mantém o horário e a confirmação encerra o aviso.
        Passport::actingAs($this->receptionist);
        $this->patchJson("/api/v1/appointments/{$appointment->id}/confirm")->assertOk();

        // Salvar a grade de novo, com a segunda ainda fechada, não pode desfazer isso.
        putReviewSchedule([Weekday::Monday])
            ->assertOk()
            ->assertJsonPath('data.flagged_for_review', []);

        $row = reviewRow($appointment);

        expect($row->status)->toBe(AppointmentStatus::Confirmed->value)
            ->and($row->review_reason)->toBeNull();
    });

    it('não remarca quando o encurtamento não deixa ninguém de fora', function (): void {
        $appointment = reviewAppointmentAt('2026-08-10 09:00', AppointmentStatus::Confirmed);

        // Nenhum dia fecha: mudar só a janela não pede revisão de ninguém.
        Passport::actingAs($this->admin);

        $this->putJson('/api/v1/clinic/settings', [
            'business_hours' => array_map(
                fn (array $day): array => [...$day, 'closing_time' => '17:00'],
                reviewGrid(),
            ),
        ])
            ->assertOk()
            ->assertJsonPath('data.flagged_for_review', []);

        $row = reviewRow($appointment);

        expect($row->status)->toBe(AppointmentStatus::Confirmed->value)
            ->and($row->review_reason)->toBeNull();
    });
});

// ─── encurtar a janela do dia ────────────────────────────────────────

describe('marcação ao encurtar a janela de um dia', function (): void {
    it('rebaixa a pendente e grava o motivo do encurtamento em quem ficou de fora', function (): void {
        // Sábado 2026-08-08: a janela vai de 08:00–18:00 para 08:00–12:00.
        $outside = reviewAppointmentAt('2026-08-08 14:00', AppointmentStatus::Confirmed);
        reviewAppointmentAt('2026-08-08 09:00', AppointmentStatus::Confirmed);

        putReviewSchedule([], [Weekday::Saturday->value => ['08:00', '12:00']])
            ->assertOk()
            ->assertJsonPath('data.flagged_for_review', [['weekday' => 6, 'count' => 1]]);

        $row = reviewRow($outside);

        expect($row->status)->toBe(AppointmentStatus::Pending->value)
            ->and($row->review_reason)->toBe(SATURDAY_SHORTENED_REASON);
    });

    it('não toca em quem continua cabendo na janela encurtada', function (): void {
        reviewAppointmentAt('2026-08-08 14:00', AppointmentStatus::Confirmed);
        $inside = reviewAppointmentAt('2026-08-08 09:00', AppointmentStatus::Confirmed);

        putReviewSchedule([], [Weekday::Saturday->value => ['08:00', '12:00']])->assertOk();

        $row = reviewRow($inside);

        expect($row->status)->toBe(AppointmentStatus::Confirmed->value)
            ->and($row->review_reason)->toBeNull();
    });

    it('não remarca quem a recepção confirmou quando a mesma grade encurtada é salva de novo', function (): void {
        $appointment = reviewAppointmentAt('2026-08-08 14:00', AppointmentStatus::Confirmed);

        putReviewSchedule([], [Weekday::Saturday->value => ['08:00', '12:00']])
            ->assertOk()
            ->assertJsonPath('data.flagged_for_review', [['weekday' => 6, 'count' => 1]]);

        // A recepção liga, o cliente aceita o horário assim mesmo e a
        // confirmação encerra o aviso.
        Passport::actingAs($this->receptionist);
        $this->patchJson("/api/v1/appointments/{$appointment->id}/confirm")->assertOk();

        putReviewSchedule([], [Weekday::Saturday->value => ['08:00', '12:00']])
            ->assertOk()
            ->assertJsonPath('data.flagged_for_review', []);

        $row = reviewRow($appointment);

        expect($row->status)->toBe(AppointmentStatus::Confirmed->value)
            ->and($row->review_reason)->toBeNull();
    });

    it('não remarca quem foi realinhado para dentro da janela nova', function (): void {
        $appointment = reviewAppointmentAt('2026-08-08 14:00', AppointmentStatus::Confirmed);

        putReviewSchedule([], [Weekday::Saturday->value => ['08:00', '12:00']])->assertOk();

        // A recepção remarca para as 09h, que cabe na janela nova.
        putReviewAppointment($appointment->fresh(), ['starts_at' => '2026-08-08T09:00:00'])->assertOk();

        // O salvamento seguinte mexe em outro dia, então a varredura roda de
        // novo — e precisa deixar de fora quem já cabe.
        putReviewSchedule([Weekday::Sunday], [Weekday::Saturday->value => ['08:00', '12:00']])
            ->assertOk()
            ->assertJsonPath('data.flagged_for_review', []);

        $row = reviewRow($appointment);

        expect($row->status)->toBe(AppointmentStatus::Pending->value)
            ->and($row->review_reason)->toBeNull();
    });
});

// ─── bordas da janela nova ───────────────────────────────────────────

describe('bordas da janela encurtada', function (): void {
    it('não marca quem começa na abertura nem quem termina no fechamento', function (string $localDateTime): void {
        // Janela nova do sábado: 08:30–12:00, com agendamentos de uma hora.
        $appointment = reviewAppointmentAt($localDateTime, AppointmentStatus::Confirmed);

        putReviewSchedule([], [Weekday::Saturday->value => ['08:30', '12:00']])
            ->assertOk()
            ->assertJsonPath('data.flagged_for_review', []);

        $row = reviewRow($appointment);

        expect($row->status)->toBe(AppointmentStatus::Confirmed->value)
            ->and($row->review_reason)->toBeNull();
    })->with([
        'começa exatamente na abertura' => '2026-08-08 08:30',
        'termina exatamente no fechamento' => '2026-08-08 11:00',
    ]);

    it('marca quem passa um minuto de qualquer das bordas', function (string $localDateTime): void {
        $appointment = reviewAppointmentAt($localDateTime, AppointmentStatus::Confirmed);

        putReviewSchedule([], [Weekday::Saturday->value => ['08:30', '12:00']])
            ->assertOk()
            ->assertJsonPath('data.flagged_for_review', [['weekday' => 6, 'count' => 1]]);

        $row = reviewRow($appointment);

        expect($row->status)->toBe(AppointmentStatus::Pending->value)
            ->and($row->review_reason)->toBe(SATURDAY_SHORTENED_REASON);
    })->with([
        'começa um minuto antes da abertura' => '2026-08-08 08:29',
        'termina um minuto depois do fechamento' => '2026-08-08 11:01',
    ]);
});

// ─── encurtar pela janela legada ─────────────────────────────────────

describe('encurtamento pela janela única da tela antiga', function (): void {
    it('marca quem ficou fora da janela propagada aos dias atendidos', function (): void {
        $outside = reviewAppointmentAt('2026-08-08 14:00', AppointmentStatus::Confirmed);
        $inside = reviewAppointmentAt('2026-08-08 09:00', AppointmentStatus::Confirmed);

        Passport::actingAs($this->admin);

        $this->putJson('/api/v1/clinic/settings', [
            'opening_time' => '08:00',
            'closing_time' => '12:00',
        ])
            ->assertOk()
            ->assertJsonPath('data.flagged_for_review', [['weekday' => 6, 'count' => 1]]);

        expect(reviewRow($outside)->status)->toBe(AppointmentStatus::Pending->value)
            ->and(reviewRow($outside)->review_reason)->toBe(SATURDAY_SHORTENED_REASON)
            ->and(reviewRow($inside)->status)->toBe(AppointmentStatus::Confirmed->value)
            ->and(reviewRow($inside)->review_reason)->toBeNull();
    });
});

// ─── salvamento que não muda o funcionamento ─────────────────────────

describe('salvamento que não muda o funcionamento', function (): void {
    it('não marca ninguém quando o PUT muda só o fuso da clínica', function (): void {
        // Termina exatamente no fechamento: se o fuso novo fosse aplicado à
        // leitura da agenda, o mesmo instante cairia depois das 18:00.
        $appointment = reviewAppointmentAt('2026-08-08 17:00', AppointmentStatus::Confirmed);

        Passport::actingAs($this->admin);

        $this->putJson('/api/v1/clinic/settings', [
            'timezone' => 'America/Noronha',
            'business_hours' => reviewGrid(),
        ])
            ->assertOk()
            ->assertJsonPath('data.timezone', 'America/Noronha')
            ->assertJsonPath('data.flagged_for_review', []);

        $row = reviewRow($appointment);

        expect($row->status)->toBe(AppointmentStatus::Confirmed->value)
            ->and($row->review_reason)->toBeNull();
    });

    it('não marca ninguém quando a mesma grade chega com os dias fora de ordem', function (): void {
        $appointment = reviewAppointmentAt('2026-08-08 14:00', AppointmentStatus::Confirmed);

        Passport::actingAs($this->admin);

        // Do sábado para o domingo: a ordem em que os dias chegam não é
        // mudança de funcionamento.
        $this->putJson('/api/v1/clinic/settings', ['business_hours' => array_reverse(reviewGrid())])
            ->assertOk()
            ->assertJsonPath('data.flagged_for_review', []);

        $row = reviewRow($appointment);

        expect($row->status)->toBe(AppointmentStatus::Confirmed->value)
            ->and($row->review_reason)->toBeNull();
    });
});

// ─── contrato do flagged_for_review ──────────────────────────────────

describe('flagged_for_review na resposta do PUT', function (): void {
    it('lista um objeto por dia marcado, em ordem de dia e sem os dias sem marcação', function (): void {
        // Segunda com um agendamento, sábado com dois, domingo fechado sem nenhum.
        reviewAppointmentAt('2026-08-10 09:00');
        reviewAppointmentAt('2026-08-08 09:00', AppointmentStatus::Confirmed);
        reviewAppointmentAt('2026-08-08 10:30');

        $flagged = putReviewSchedule([Weekday::Sunday, Weekday::Monday, Weekday::Saturday])
            ->assertOk()
            ->json('data.flagged_for_review');

        expect($flagged)->toBe([
            ['weekday' => 1, 'count' => 1],
            ['weekday' => 6, 'count' => 2],
        ]);
    });

    it('devolve lista vazia quando nada foi marcado', function (): void {
        putReviewSchedule()
            ->assertOk()
            ->assertJsonPath('data.flagged_for_review', []);
    });

    it('devolve lista vazia também no PUT legado, que nunca fecha dia', function (): void {
        $appointment = reviewAppointmentAt('2026-08-10 09:00', AppointmentStatus::Confirmed);

        Passport::actingAs($this->admin);

        $this->putJson('/api/v1/clinic/settings', [
            'opening_time' => '09:00',
            'closing_time' => '17:00',
        ])
            ->assertOk()
            ->assertJsonPath('data.flagged_for_review', []);

        $row = reviewRow($appointment);

        expect($row->status)->toBe(AppointmentStatus::Confirmed->value)
            ->and($row->review_reason)->toBeNull();
    });

    it('não aparece no GET da configuração', function (): void {
        reviewAppointmentAt('2026-08-10 09:00');

        putReviewSchedule([Weekday::Monday])
            ->assertOk()
            ->assertJsonPath('data.flagged_for_review', [['weekday' => 1, 'count' => 1]]);

        Passport::actingAs($this->admin);

        $this->getJson('/api/v1/clinic/settings')
            ->assertOk()
            ->assertJsonCount(7, 'data.business_hours')
            ->assertJsonMissingPath('data.flagged_for_review');
    });
});

// ─── o que limpa o motivo ────────────────────────────────────────────

describe('realinhamento encerra o aviso', function (): void {
    it('reagendar para outro dia limpa o motivo', function (): void {
        $appointment = reviewAppointmentAt('2026-08-10 09:00', AppointmentStatus::Confirmed);

        putReviewSchedule([Weekday::Monday])->assertOk();

        expect(reviewRow($appointment)->review_reason)->toBe(MONDAY_REASON);

        // Quarta 2026-08-12 continua atendida.
        putReviewAppointment($appointment, ['starts_at' => '2026-08-12T09:00:00'])
            ->assertOk()
            ->assertJsonPath('data.review_reason', null);

        $row = reviewRow($appointment);

        expect($row->review_reason)->toBeNull()
            ->and($row->status)->toBe(AppointmentStatus::Pending->value);
    });

    it('confirmar limpa o motivo', function (): void {
        $appointment = reviewAppointmentAt('2026-08-10 09:00', AppointmentStatus::Confirmed);

        putReviewSchedule([Weekday::Monday])->assertOk();

        Passport::actingAs($this->receptionist);

        $this->patchJson("/api/v1/appointments/{$appointment->id}/confirm")
            ->assertOk()
            ->assertJsonPath('data.status', AppointmentStatus::Confirmed->value)
            ->assertJsonPath('data.review_reason', null);

        expect(reviewRow($appointment)->review_reason)->toBeNull();
    });

    it('editar sem mudar o horário não limpa o motivo', function (): void {
        $appointment = reviewAppointmentAt('2026-08-10 09:00', AppointmentStatus::Confirmed);

        putReviewSchedule([Weekday::Monday])->assertOk();

        // A segunda volta a ser atendida, mas o realinhamento com o cliente
        // continua pendente — e a edição não é ele.
        putReviewSchedule()->assertOk();

        putReviewAppointment($appointment->fresh(), ['notes' => 'Cliente ainda não retornou a ligação.'])
            ->assertOk()
            ->assertJsonPath('data.notes', 'Cliente ainda não retornou a ligação.')
            ->assertJsonPath('data.review_reason', MONDAY_REASON);

        expect(reviewRow($appointment)->review_reason)->toBe(MONDAY_REASON);
    });
});

// ─── o desfecho do atendimento também encerra o aviso ────────────────

describe('desfecho do atendimento encerra o aviso', function (): void {
    it('cancelar pela recepção limpa o motivo no mesmo passo em que grava o cancelamento', function (): void {
        $appointment = reviewAppointmentAt('2026-08-10 09:00', AppointmentStatus::Confirmed);

        putReviewSchedule([Weekday::Monday])->assertOk();

        expect(reviewRow($appointment)->review_reason)->toBe(MONDAY_REASON);

        Passport::actingAs($this->receptionist);

        $this->patchJson("/api/v1/appointments/{$appointment->id}/cancel", ['reason' => 'Cliente desistiu na ligação.'])
            ->assertOk()
            ->assertJsonPath('data.status', AppointmentStatus::Cancelled->value)
            ->assertJsonPath('data.late_cancellation', false)
            ->assertJsonPath('data.review_reason', null);

        $row = reviewRow($appointment);

        expect($row->review_reason)->toBeNull()
            ->and($row->cancelled_at)->not->toBeNull();

        $this->assertDatabaseHas('appointments', [
            'id' => $appointment->id,
            'status' => AppointmentStatus::Cancelled->value,
            'cancellation_reason' => 'Cliente desistiu na ligação.',
            'late_cancellation' => false,
        ]);
    });

    it('cancelar pelo portal do cliente limpa o motivo', function (): void {
        $appointment = reviewAppointmentAt('2026-08-10 09:00', AppointmentStatus::Confirmed);

        putReviewSchedule([Weekday::Monday])->assertOk();

        expect(reviewRow($appointment)->review_reason)->toBe(MONDAY_REASON);

        // Referência 2026-08-05: o cliente está a cinco dias do horário, bem
        // além das 24h que o portal exige.
        Passport::actingAs($this->client);

        $this->patchJson("/api/v1/portal/appointments/{$appointment->id}/cancel")
            ->assertOk()
            ->assertJsonPath('data.status', AppointmentStatus::Cancelled->value);

        $row = reviewRow($appointment);

        expect($row->review_reason)->toBeNull()
            ->and($row->status)->toBe(AppointmentStatus::Cancelled->value)
            ->and($row->cancelled_at)->not->toBeNull();
    });

    it('iniciar o atendimento limpa o motivo', function (): void {
        $appointment = reviewAppointmentAt('2026-08-10 09:00', AppointmentStatus::Confirmed);

        putReviewSchedule([Weekday::Monday])->assertOk();

        expect(reviewRow($appointment)->review_reason)->toBe(MONDAY_REASON);

        Passport::actingAs($this->receptionist);

        $this->patchJson("/api/v1/appointments/{$appointment->id}/check-in")
            ->assertOk()
            ->assertJsonPath('data.status', AppointmentStatus::InProgress->value)
            ->assertJsonPath('data.review_reason', null);

        $row = reviewRow($appointment);

        expect($row->review_reason)->toBeNull()
            ->and($row->status)->toBe(AppointmentStatus::InProgress->value);
    });

    it('marcar falta limpa o motivo', function (): void {
        $appointment = reviewAppointmentAt('2026-08-10 09:00', AppointmentStatus::Confirmed);

        putReviewSchedule([Weekday::Monday])->assertOk();

        expect(reviewRow($appointment)->review_reason)->toBe(MONDAY_REASON);

        // 2026-08-10 12:10 UTC é 09:10 em São Paulo: dez minutos depois do
        // início, quando a falta já pode ser registrada.
        Carbon::setTestNow('2026-08-10 12:10:00');

        Passport::actingAs($this->receptionist);

        $this->patchJson("/api/v1/appointments/{$appointment->id}/no-show")
            ->assertOk()
            ->assertJsonPath('data.status', AppointmentStatus::NoShow->value)
            ->assertJsonPath('data.review_reason', null);

        $row = reviewRow($appointment);

        expect($row->review_reason)->toBeNull()
            ->and($row->status)->toBe(AppointmentStatus::NoShow->value);
    });
});

// ─── transição recusada não encerra o aviso ──────────────────────────

describe('transição recusada mantém o aviso', function (): void {
    it('mantém o motivo quando a falta é recusada por o atendimento não ter começado', function (): void {
        $appointment = reviewAppointmentAt('2026-08-10 09:00', AppointmentStatus::Confirmed);

        putReviewSchedule([Weekday::Monday])->assertOk();

        Passport::actingAs($this->receptionist);

        $this->patchJson("/api/v1/appointments/{$appointment->id}/no-show")
            ->assertUnprocessable()
            ->assertJsonPath('code', 'VALIDATION_ERROR');

        $row = reviewRow($appointment);

        expect($row->review_reason)->toBe(MONDAY_REASON)
            ->and($row->status)->toBe(AppointmentStatus::Pending->value);
    });

    it('mantém o motivo quando o portal recusa o cancelamento com menos de 24h', function (): void {
        $appointment = reviewAppointmentAt('2026-08-10 09:00', AppointmentStatus::Confirmed);

        putReviewSchedule([Weekday::Monday])->assertOk();

        // 2026-08-10 06:00 UTC: faltam seis horas para o início às 12:00 UTC.
        Carbon::setTestNow('2026-08-10 06:00:00');

        Passport::actingAs($this->client);

        $this->patchJson("/api/v1/portal/appointments/{$appointment->id}/cancel")
            ->assertUnprocessable()
            ->assertJsonPath('code', 'VALIDATION_ERROR');

        $row = reviewRow($appointment);

        expect($row->review_reason)->toBe(MONDAY_REASON)
            ->and($row->status)->toBe(AppointmentStatus::Pending->value)
            ->and($row->cancelled_at)->toBeNull();
    });
});

// ─── reabrir o dia não desfaz a marcação ─────────────────────────────

describe('reabrir o dia', function (): void {
    it('mantém o motivo e o estado pendente de quem já tinha sido marcado', function (): void {
        $appointment = reviewAppointmentAt('2026-08-10 09:00', AppointmentStatus::Confirmed);

        putReviewSchedule([Weekday::Monday])->assertOk();

        putReviewSchedule()
            ->assertOk()
            ->assertJsonPath('data.business_hours.1.is_open', true)
            ->assertJsonPath('data.flagged_for_review', []);

        $row = reviewRow($appointment);

        expect($row->review_reason)->toBe(MONDAY_REASON)
            ->and($row->status)->toBe(AppointmentStatus::Pending->value);
    });
});

// ─── Recusa de dia fechado aponta a próxima data atendida ────────────────────

describe('próxima data atendida a partir do dia recusado', function (): void {
    it('salta os dias fechados seguidos e aponta o primeiro atendido depois do dia recusado', function (): void {
        WeeklyScheduleFixtures::close($this->clinic, Weekday::Monday, Weekday::Tuesday, Weekday::Wednesday);

        // Segunda 2026-08-10 é o dia pedido; terça e quarta também estão
        // fechadas, então a primeira data atendida é a quinta 13/08.
        expect(closedDayMessageFor($this->clinic, '2026-08-10 09:00'))
            ->toBe('A clínica não atende neste dia. A próxima data em que a clínica atende é 13/08/2026.')
            ->not->toContain('10/08/2026');
    });

    it('atravessa a virada da semana quando só o mesmo dia da semana seguinte volta a atender', function (): void {
        WeeklyScheduleFixtures::close(
            $this->clinic,
            Weekday::Tuesday,
            Weekday::Wednesday,
            Weekday::Thursday,
            Weekday::Friday,
            Weekday::Saturday,
            Weekday::Sunday,
        );

        // Só a segunda-feira segue aberta: pedir a terça 2026-08-11 leva à
        // segunda 17/08, seis dias adiante — a borda da varredura.
        expect(closedDayMessageFor($this->clinic, '2026-08-11 09:00'))
            ->toBe('A clínica não atende neste dia. A próxima data em que a clínica atende é 17/08/2026.');
    });

    it('não promete data nenhuma quando a clínica deixou de atender em todos os dias', function (): void {
        WeeklyScheduleFixtures::close($this->clinic, ...Weekday::cases());

        expect(closedDayMessageFor($this->clinic, '2026-08-10 09:00'))
            ->toBe('A clínica não atende neste dia.');
    });

    it('confere a janela na edição do agendamento passado, que o estado não barra mais', function (): void {
        $past = reviewAppointmentAt('2026-08-03 09:00');

        WeeklyScheduleFixtures::close($this->clinic, Weekday::Monday);

        // A segunda deixou de ser atendida, então a correção retroativa esbarra
        // na grade — e não mais numa recusa por o agendamento ter passado.
        putReviewAppointment($past)
            ->assertUnprocessable()
            ->assertJsonPath('code', 'VALIDATION_ERROR')
            ->assertJsonValidationErrors('starts_at', 'details')
            ->assertJsonMissingPath('details.status');
    });

    it('continua apontando a data futura correta quando o dia recusado ainda não chegou', function (): void {
        WeeklyScheduleFixtures::close($this->clinic, Weekday::Sunday);

        Passport::actingAs($this->receptionist);

        $response = $this->postJson('/api/v1/appointments', [
            'client_id' => $this->client->id,
            'professional_id' => $this->professional->id,
            'procedure_id' => $this->procedure->id,
            'room_id' => $this->room->id,
            'starts_at' => '2026-08-09T09:00:00',
        ])->assertUnprocessable();

        expect($response->json('details.starts_at')[0])
            ->toBe('A clínica não atende neste dia. A próxima data em que a clínica atende é 10/08/2026.');
    });
});

// ─── Exposição do motivo por resource ────────────────────────────────────────

describe('review_reason nos resources', function (): void {
    it('aparece na agenda da recepção', function (): void {
        $appointment = reviewAppointmentAt('2026-08-10 09:00', AppointmentStatus::Confirmed);

        putReviewSchedule([Weekday::Monday])->assertOk();

        Passport::actingAs($this->receptionist);

        $this->getJson('/api/v1/appointments?date=2026-08-10')
            ->assertOk()
            ->assertJsonPath('data.0.id', $appointment->id)
            ->assertJsonPath('data.0.review_reason', MONDAY_REASON);
    });

    it('não aparece no histórico do cliente', function (): void {
        $appointment = reviewAppointmentAt('2026-08-10 09:00', AppointmentStatus::Confirmed);

        putReviewSchedule([Weekday::Monday])->assertOk();

        Passport::actingAs($this->receptionist);

        $this->getJson("/api/v1/clients/{$this->client->id}/appointments")
            ->assertOk()
            ->assertJsonPath('data.0.id', $appointment->id)
            ->assertJsonMissingPath('data.0.review_reason');
    });
});

// ─── Isolamento entre clínicas ───────────────────────────────────────────────

describe('isolamento entre clínicas na marcação', function (): void {
    it('fechar o dia na clínica A não marca o agendamento da clínica B', function (): void {
        $clinicB = Clinic::factory()->create();

        $appointmentB = Appointment::factory()->create([
            'clinic_id' => $clinicB->id,
            'starts_at' => Carbon::parse('2026-08-10 09:00', $clinicB->timezone)->utc(),
            'ends_at' => Carbon::parse('2026-08-10 10:00', $clinicB->timezone)->utc(),
            'status' => AppointmentStatus::Confirmed,
        ]);

        $appointmentA = reviewAppointmentAt('2026-08-10 09:00', AppointmentStatus::Confirmed);

        putReviewSchedule([Weekday::Monday])
            ->assertOk()
            ->assertJsonPath('data.flagged_for_review', [['weekday' => 1, 'count' => 1]]);

        $rowB = reviewRow($appointmentB);

        expect($rowB->status)->toBe(AppointmentStatus::Confirmed->value)
            ->and($rowB->review_reason)->toBeNull()
            ->and(reviewRow($appointmentA)->review_reason)->toBe(MONDAY_REASON);
    });
});
