<?php

declare(strict_types=1);

use App\Enums\AppointmentStatus;
use App\Enums\Weekday;
use App\Exceptions\ClinicScheduleException;
use App\Models\Appointment;
use App\Models\Clinic;
use App\Services\Appointment\AppointmentTimeRules;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Testing\TestResponse;
use Laravel\Passport\Passport;
use Tests\Support\WeeklyScheduleFixtures;
use Tests\TestCase;

uses(RefreshDatabase::class);

/**
 * A grade de slots (GET /appointments/availability e as sugestões do 409) sai da
 * mesma janela por dia da semana que valida a criação: dia não atendido não tem
 * slot, e nenhum slot oferecido pode ser recusado pela criação.
 */

/** GET /appointments/availability para o dia informado (Y-m-d). */
function availabilityGridResponse(string $date): TestResponse
{
    /** @var TestCase $test */
    $test = test();

    Passport::actingAs($test->receptionist);

    return $test->getJson('/api/v1/appointments/availability?'.http_build_query([
        'professional_id' => $test->professional->id,
        'procedure_id' => $test->procedure->id,
        'date' => $date,
    ]));
}

/** @return list<string> horários de início (ISO 8601) oferecidos para o dia */
function availabilityGridSlots(string $date): array
{
    return availabilityGridResponse($date)->assertOk()->json('data');
}

/** POST /appointments no horário informado, como recepcionista da clínica. */
function postGridAppointmentAt(string $startsAt): TestResponse
{
    /** @var TestCase $test */
    $test = test();

    Passport::actingAs($test->receptionist);

    return $test->postJson('/api/v1/appointments', [
        'client_id' => $test->client->id,
        'professional_id' => $test->professional->id,
        'procedure_id' => $test->procedure->id,
        'room_id' => $test->room->id,
        'starts_at' => $startsAt,
    ]);
}

/** PUT /appointments/{id} reagendando para o horário informado. */
function putGridAppointmentAt(Appointment $appointment, string $startsAt): TestResponse
{
    /** @var TestCase $test */
    $test = test();

    Passport::actingAs($test->receptionist);

    return $test->putJson("/api/v1/appointments/{$appointment->id}", [
        'professional_id' => $test->professional->id,
        'procedure_id' => $test->procedure->id,
        'room_id' => $test->room->id,
        'starts_at' => $startsAt,
    ]);
}

/** Agendamento do profissional/sala do cenário, ocupando o intervalo em UTC. */
function bookGridAppointment(string $startsAtUtc, string $endsAtUtc): Appointment
{
    /** @var TestCase $test */
    $test = test();

    return Appointment::factory()->create([
        'clinic_id' => $test->clinic->id,
        'client_id' => $test->client->id,
        'professional_id' => $test->professional->id,
        'procedure_id' => $test->procedure->id,
        'room_id' => $test->room->id,
        'starts_at' => Carbon::parse($startsAtUtc, 'UTC'),
        'ends_at' => Carbon::parse($endsAtUtc, 'UTC'),
        'status' => AppointmentStatus::Pending,
    ]);
}

/**
 * Libera a agenda mantendo o histórico: o soft delete passa pelo model, então o
 * horário volta a estar livre tanto para a verificação em PHP quanto para as
 * constraints de sobreposição do banco.
 */
function releaseGridAgenda(): void
{
    Appointment::query()->delete();
}

/** @return list<string> mensagens de erro do campo `starts_at` */
function gridErrors(TestResponse $response): array
{
    return $response->json('details.starts_at') ?? [];
}

// ─── Dia não atendido ────────────────────────────────────────────────────────

it('devolve grade vazia no dia não atendido sem afetar os demais dias', function (): void {
    Carbon::setTestNow('2026-08-04 12:00:00');

    WeeklyScheduleFixtures::boot($this);
    WeeklyScheduleFixtures::close($this->clinic, Weekday::Saturday);

    // Sábado 2026-08-08 fechado: lista vazia, não erro.
    availabilityGridResponse('2026-08-08')
        ->assertOk()
        ->assertJsonPath('data', []);

    // A segunda seguinte continua com a grade inteira do dia atendido.
    $monday = availabilityGridSlots('2026-08-10');

    expect($monday[0])->toBe('2026-08-10T11:00:00.000000Z')
        ->and(end($monday))->toBe('2026-08-10T20:00:00.000000Z');
});

// ─── Janela própria de cada dia ──────────────────────────────────────────────

it('encerra a grade no último início que cabe na janela do dia consultado', function (): void {
    Carbon::setTestNow('2026-08-04 12:00:00');

    WeeklyScheduleFixtures::boot($this);
    WeeklyScheduleFixtures::open($this->clinic, Weekday::Saturday, '08:00', '12:00');

    $saturday = availabilityGridSlots('2026-08-08');

    // Procedimento de 60 min: o último início termina exatamente no fechamento.
    expect($saturday[0])->toBe('2026-08-08T11:00:00.000000Z')
        ->and(end($saturday))->toBe('2026-08-08T14:00:00.000000Z')
        ->and($saturday)->toHaveCount(7)
        ->and($saturday)->not->toContain('2026-08-08T14:30:00.000000Z')
        ->and($saturday)->not->toContain('2026-08-08T15:00:00.000000Z');

    // Reduzir o sábado não encurta a segunda: cada dia tem a sua janela.
    $monday = availabilityGridSlots('2026-08-10');

    expect($monday[0])->toBe('2026-08-10T11:00:00.000000Z')
        ->and(end($monday))->toBe('2026-08-10T20:00:00.000000Z')
        ->and($monday)->toHaveCount(19);
});

// ─── Grade e criação concordam ───────────────────────────────────────────────

it('aceita a criação em todos os slots oferecidos e recusa o horário seguinte ao último', function (): void {
    Carbon::setTestNow('2026-08-04 12:00:00');

    WeeklyScheduleFixtures::boot($this);
    WeeklyScheduleFixtures::open($this->clinic, Weekday::Saturday, '08:00', '12:00');

    $slots = availabilityGridSlots('2026-08-08');

    expect($slots)->not->toBeEmpty();

    // Todo slot oferecido é reservável — inclusive o último, que é a borda do
    // fechamento. A agenda é liberada entre as reservas porque os slots de 60 min
    // com passo de 30 min se sobrepõem entre si.
    $lastCreated = null;

    foreach ($slots as $slot) {
        $lastCreated = postGridAppointmentAt($slot)
            ->assertCreated()
            ->assertJsonPath('data.starts_at', $slot);

        releaseGridAgenda();
    }

    // O último slot termina exatamente no fechamento (12:00 local).
    $endsAt = Carbon::parse($lastCreated->json('data.ends_at'))->setTimezone($this->clinic->timezone);

    expect($endsAt->format('Y-m-d H:i'))->toBe('2026-08-08 12:00');

    // Meia hora depois do último início a grade não oferece nada — e a criação
    // também não aceita, com a agenda livre (nenhum conflito para mascarar).
    $refused = postGridAppointmentAt('2026-08-08T11:30:00-03:00')
        ->assertUnprocessable()
        ->assertJsonValidationErrors('starts_at', 'details');

    expect(gridErrors($refused)[0])
        ->toBe('O atendimento precisa ocorrer dentro do horário de funcionamento da clínica (08:00 às 12:00).');

    // Cada slot virou um agendamento; todos foram liberados pelo soft delete, e
    // nenhum agendamento sobrou ativo na agenda.
    expect(Appointment::withTrashed()->count())->toBe(count($slots))
        ->and(Appointment::query()->count())->toBe(0);
});

// ─── Duração fora do passo da grade ──────────────────────────────────────────

it('oferece como último slot o que ainda termina até o fechamento quando a duração não fecha com o passo da grade', function (int $duration, string $lastStart, int $slotCount, string $beyond, string $lastEnd): void {
    Carbon::setTestNow('2026-08-04 12:00:00');

    WeeklyScheduleFixtures::boot($this, durationMinutes: $duration);
    WeeklyScheduleFixtures::open($this->clinic, Weekday::Saturday, '08:00', '12:00');

    $slots = availabilityGridSlots('2026-08-08');

    expect($slots[0])->toBe('2026-08-08T11:00:00.000000Z')
        ->and(end($slots))->toBe(Carbon::parse("2026-08-08T{$lastStart}:00-03:00")->toISOString())
        ->and($slots)->toHaveCount($slotCount)
        ->and($slots)->not->toContain(Carbon::parse("2026-08-08T{$beyond}:00-03:00")->toISOString());

    // O passo seguinte ao último slot estouraria o fechamento — recusado pela
    // criação antes de qualquer reserva ocupar a agenda.
    $refused = postGridAppointmentAt("2026-08-08T{$beyond}:00-03:00")
        ->assertUnprocessable()
        ->assertJsonValidationErrors('starts_at', 'details');

    expect(gridErrors($refused)[0])
        ->toBe('O atendimento precisa ocorrer dentro do horário de funcionamento da clínica (08:00 às 12:00).');

    // E o último slot oferecido é aceito, terminando dentro do fechamento.
    $created = postGridAppointmentAt("2026-08-08T{$lastStart}:00-03:00")->assertCreated();

    $endsAt = Carbon::parse($created->json('data.ends_at'))->setTimezone($this->clinic->timezone);

    expect($endsAt->format('Y-m-d H:i'))->toBe("2026-08-08 {$lastEnd}");

    $this->assertDatabaseCount('appointments', 1);
})->with([
    'procedimento de 45 min' => [45, '11:00', 7, '11:30', '11:45'],
    'procedimento de 90 min' => [90, '10:30', 6, '11:00', '12:00'],
]);

// ─── Antecedência mínima dentro da janela do dia ─────────────────────────────

it('recorta a grade pela antecedência mínima sem sair da janela daquele dia', function (): void {
    // "Agora" = 12:10 UTC = 09:10 no sábado em São Paulo; antecedência de 1h
    // empurra o primeiro início agendável para 10:10 local.
    Carbon::setTestNow('2026-08-08 12:10:00');

    WeeklyScheduleFixtures::boot($this);
    WeeklyScheduleFixtures::open($this->clinic, Weekday::Saturday, '08:00', '12:00');

    // Do piso da antecedência até o fechamento sobram exatamente dois inícios.
    expect(availabilityGridSlots('2026-08-08'))->toBe([
        '2026-08-08T13:30:00.000000Z',
        '2026-08-08T14:00:00.000000Z',
    ]);

    // O primeiro slot oferecido é aceito; meia hora antes dele, ainda dentro da
    // janela, a criação recusa pela antecedência — não pelo funcionamento.
    $tooSoon = postGridAppointmentAt('2026-08-08T10:00:00-03:00')
        ->assertUnprocessable()
        ->assertJsonValidationErrors('starts_at', 'details');

    expect(gridErrors($tooSoon)[0])->toBe('O agendamento deve ter no mínimo 1 hora de antecedência.');

    postGridAppointmentAt('2026-08-08T10:30:00-03:00')->assertCreated();

    // A antecedência recorta só o dia em curso: a segunda seguinte sai inteira.
    $monday = availabilityGridSlots('2026-08-10');

    expect($monday[0])->toBe('2026-08-10T11:00:00.000000Z')
        ->and($monday)->toHaveCount(19);
});

// ─── Dia consultado lido no fuso da clínica ──────────────────────────────────

it('resolve o dia consultado no fuso da clínica mesmo quando a janela atravessa a virada em UTC', function (): void {
    Carbon::setTestNow('2026-08-04 12:00:00');

    WeeklyScheduleFixtures::boot($this);
    // Sexta à noite em São Paulo já é sábado em UTC; as duas janelas diferem.
    WeeklyScheduleFixtures::open($this->clinic, Weekday::Friday, '18:00', '23:30');
    WeeklyScheduleFixtures::open($this->clinic, Weekday::Saturday, '08:00', '12:00');

    $friday = availabilityGridSlots('2026-08-07');

    expect($friday[0])->toBe('2026-08-07T21:00:00.000000Z')
        ->and($friday)->toContain('2026-08-08T00:00:00.000000Z')
        ->and(end($friday))->toBe('2026-08-08T01:30:00.000000Z')
        ->and($friday)->toHaveCount(10);

    // Nada da janela do sábado vaza para a consulta da sexta.
    foreach ($friday as $slot) {
        expect(Carbon::parse($slot)->setTimezone('America/Sao_Paulo')->toDateString())->toBe('2026-08-07');
    }

    // E consultar o sábado devolve a janela do sábado, não a da sexta.
    $saturday = availabilityGridSlots('2026-08-08');

    expect($saturday[0])->toBe('2026-08-08T11:00:00.000000Z')
        ->and(end($saturday))->toBe('2026-08-08T14:00:00.000000Z');
});

it('devolve a janela do dia local para o mesmo instante escrito em hora local ou em UTC', function (): void {
    Carbon::setTestNow('2026-08-04 12:00:00');

    $clinic = Clinic::factory()->create();
    WeeklyScheduleFixtures::open($clinic, Weekday::Friday, '18:00', '23:30');
    WeeklyScheduleFixtures::open($clinic, Weekday::Saturday, '08:00', '12:00');
    WeeklyScheduleFixtures::close($clinic, Weekday::Sunday);

    $rules = app(AppointmentTimeRules::class);

    // 22:00 de sexta em São Paulo é o mesmo instante que 01:00 de sábado em UTC.
    $local = Carbon::parse('2026-08-07 22:00:00', 'America/Sao_Paulo');
    $utc = $local->copy()->utc();

    expect($utc->format('Y-m-d H:i'))->toBe('2026-08-08 01:00');

    foreach (['hora local' => $local, 'mesmo instante em UTC' => $utc] as $form => $date) {
        $window = $rules->businessWindowFor($clinic, $date);

        expect($window)->not->toBeNull("janela ausente para {$form}");

        [$opening, $closing] = $window;

        expect($opening->format('Y-m-d H:i'))->toBe('2026-08-07 18:00', "abertura errada para {$form}")
            ->and($closing->format('Y-m-d H:i'))->toBe('2026-08-07 23:30', "fechamento errado para {$form}");
    }

    // Dia não atendido não tem janela — é o que zera a grade.
    expect($rules->businessWindowFor($clinic, Carbon::parse('2026-08-09 12:00:00', 'UTC')))->toBeNull();
});

// ─── Fuso próprio da clínica ─────────────────────────────────────────────────

it('monta a grade do dia no fuso da clínica quando ele não é o de São Paulo', function (): void {
    Carbon::setTestNow('2026-08-04 12:00:00');

    // Manaus é -04:00 e não tem horário de verão: 08:00 local é 12:00 em UTC.
    WeeklyScheduleFixtures::boot($this, ['timezone' => 'America/Manaus']);
    WeeklyScheduleFixtures::open($this->clinic, Weekday::Saturday, '08:00', '12:00');

    $saturday = availabilityGridSlots('2026-08-08');

    expect($saturday[0])->toBe('2026-08-08T12:00:00.000000Z')
        ->and(end($saturday))->toBe('2026-08-08T15:00:00.000000Z')
        ->and($saturday)->toHaveCount(7);

    // Todo slot sai em UTC com Z, e a janela é a do relógio local —
    // 11:00 em Manaus (12:00 em SP) ainda é o último início, não o primeiro fora.
    foreach ($saturday as $slot) {
        expect($slot)->toEndWith('.000000Z');
    }

    // O último slot oferecido é aceito e termina exatamente no fechamento local.
    $created = postGridAppointmentAt('2026-08-08T11:00:00-04:00')->assertCreated();

    $endsAt = Carbon::parse($created->json('data.ends_at'))->setTimezone('America/Manaus');

    expect($endsAt->format('Y-m-d H:i'))->toBe('2026-08-08 12:00');

    // E o instante que seria válido em São Paulo (11:00 -03:00 = 10:00 local)
    // não engana a janela do fuso da clínica na outra ponta: 11:30 local estoura.
    $refused = postGridAppointmentAt('2026-08-08T11:30:00-04:00')
        ->assertUnprocessable()
        ->assertJsonValidationErrors('starts_at', 'details');

    expect(gridErrors($refused)[0])
        ->toBe('O atendimento precisa ocorrer dentro do horário de funcionamento da clínica (08:00 às 12:00).');
});

// ─── Grade defeituosa vista pela disponibilidade ─────────────────────────────

it('falha com 500 na disponibilidade quando o dia atendido está sem janela na grade', function (): void {
    Carbon::setTestNow('2026-08-04 12:00:00');

    WeeklyScheduleFixtures::boot($this);
    WeeklyScheduleFixtures::openWithoutWindow($this->clinic, Weekday::Saturday);

    // Defeito de dados não pode virar "dia fechado": a grade vazia esconderia o
    // problema e a clínica pareceria não atender no sábado.
    availabilityGridResponse('2026-08-08')->assertStatus(500);

    // O dia íntegro continua respondendo normalmente.
    expect(availabilityGridSlots('2026-08-10'))->toHaveCount(19);
});

it('falha nomeando o defeito quando a grade não tem a linha do dia consultado', function (): void {
    Carbon::setTestNow('2026-08-04 12:00:00');

    WeeklyScheduleFixtures::boot($this);
    WeeklyScheduleFixtures::removeWeekday($this->clinic, Weekday::Saturday);

    $this->withoutExceptionHandling();

    expect(fn (): TestResponse => availabilityGridResponse('2026-08-08'))
        ->toThrow(ClinicScheduleException::class, 'Clínica sem grade de funcionamento para o dia solicitado: 2026-08-08.');
});

// ─── Sugestões do conflito ───────────────────────────────────────────────────

it('sugere no conflito apenas horários dentro da janela do dia do agendamento', function (): void {
    Carbon::setTestNow('2026-08-04 12:00:00');

    WeeklyScheduleFixtures::boot($this);
    WeeklyScheduleFixtures::open($this->clinic, Weekday::Saturday, '08:00', '12:00');

    // Profissional ocupado 10:00–11:00 local (13:00–14:00 UTC) no sábado e na segunda.
    foreach (['2026-08-08', '2026-08-10'] as $day) {
        bookGridAppointment("{$day} 13:00:00", "{$day} 14:00:00");
    }

    // Sábado fecha 12:00: depois do conflito só sobra 11:00.
    $saturday = postGridAppointmentAt('2026-08-08T10:30:00-03:00')
        ->assertStatus(409)
        ->assertJsonPath('conflict', 'professional');

    expect($saturday->json('suggestions'))->toBe(['2026-08-08T14:00:00.000000Z']);

    // Mesmo conflito na segunda, que fecha 18:00: as três alternativas seguintes.
    $monday = postGridAppointmentAt('2026-08-10T10:30:00-03:00')
        ->assertStatus(409)
        ->assertJsonPath('conflict', 'professional');

    expect($monday->json('suggestions'))->toBe([
        '2026-08-10T14:00:00.000000Z',
        '2026-08-10T14:30:00.000000Z',
        '2026-08-10T15:00:00.000000Z',
    ]);
});

it('não sugere horário nenhum quando o conflito ocupa o fim da janela do dia', function (): void {
    Carbon::setTestNow('2026-08-04 12:00:00');

    WeeklyScheduleFixtures::boot($this);
    WeeklyScheduleFixtures::open($this->clinic, Weekday::Saturday, '08:00', '12:00');

    // Ocupa 11:00–12:00 local (14:00–15:00 UTC), o último slot do sábado.
    bookGridAppointment('2026-08-08 14:00:00', '2026-08-08 15:00:00');

    $response = postGridAppointmentAt('2026-08-08T11:00:00-03:00')
        ->assertStatus(409)
        ->assertJsonPath('conflict', 'professional');

    // Nada além do fechamento é oferecido como alternativa.
    expect($response->json('suggestions'))->toBe([]);
});

it('sugere no reagendamento o horário que o próprio agendamento ocupa, sem passar do fechamento do dia', function (): void {
    Carbon::setTestNow('2026-08-04 12:00:00');

    WeeklyScheduleFixtures::boot($this);
    WeeklyScheduleFixtures::open($this->clinic, Weekday::Saturday, '08:00', '12:00');

    // Outro agendamento ocupa 10:00–11:00 local (13:00–14:00 UTC).
    bookGridAppointment('2026-08-08 13:00:00', '2026-08-08 14:00:00');

    // O agendamento a reagendar ocupa 11:00–12:00 local, o último slot do dia.
    $rescheduled = bookGridAppointment('2026-08-08 14:00:00', '2026-08-08 15:00:00');

    // Um agendamento novo às 10:30 conflita e não tem alternativa: o 11:00 está
    // tomado pelo próprio $rescheduled e o dia fecha às 12:00.
    $created = postGridAppointmentAt('2026-08-08T10:30:00-03:00')
        ->assertStatus(409)
        ->assertJsonPath('conflict', 'professional');

    expect($created->json('suggestions'))->toBe([]);

    // Já o reagendamento do próprio $rescheduled para 10:30 conflita igual, mas
    // enxerga o 11:00 livre — ele não disputa consigo mesmo — e para aí, porque
    // 11:30 estouraria o fechamento do sábado.
    $updated = putGridAppointmentAt($rescheduled, '2026-08-08T10:30:00-03:00')
        ->assertStatus(409)
        ->assertJsonPath('conflict', 'professional');

    expect($updated->json('suggestions'))->toBe(['2026-08-08T14:00:00.000000Z']);

    // O reagendamento recusado não moveu nada.
    expect($rescheduled->refresh()->starts_at->format('Y-m-d H:i'))->toBe('2026-08-08 14:00');
});
