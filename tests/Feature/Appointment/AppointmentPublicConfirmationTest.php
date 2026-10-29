<?php

declare(strict_types=1);

use App\Enums\AppointmentReminderStatus;
use App\Enums\AppointmentStatus;
use App\Models\Appointment;
use App\Models\AppointmentReminder;
use App\Models\Clinic;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Laravel\Passport\Passport;
use Spatie\Activitylog\Models\Activity;
use Spatie\Permission\PermissionRegistrar;

uses(RefreshDatabase::class);

const PUBLIC_CONFIRMATION_URL = '/api/v1/appointment-confirmation';
const PUBLIC_CONFIRMATION_NOW_UTC = '2026-11-03 13:00:00';
const PUBLIC_CONFIRMATION_CLINIC_NAME = 'Clínica Exemplo';
const PUBLIC_CONFIRMATION_LINK_INVALID_MESSAGE = 'Este link não é válido. Confira se abriu o endereço completo do e-mail ou fale com a clínica.';
const PUBLIC_CONFIRMATION_CANCELLED_MESSAGE = 'Este atendimento foi cancelado. Para remarcar, fale com a clínica.';
const PUBLIC_CONFIRMATION_EXPIRED_MESSAGE = 'Este link expirou.';
const PUBLIC_CONFIRMATION_UNDER_REVIEW_MESSAGE = 'Este horário precisa ser revisto pela clínica. Aguarde o contato dela.';
const PUBLIC_CONFIRMATION_REVIEW_REASON = 'Sala em manutenção';

beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse(PUBLIC_CONFIRMATION_NOW_UTC, 'UTC'));
});

/**
 * @return array{0: Appointment, 1: string}
 */
function publicConfirmationLink(array $appointment = [], string $timezone = 'America/Sao_Paulo', string $localStart = '2026-11-04 14:00:00'): array
{
    $clinic = Clinic::factory()->create(['name' => PUBLIC_CONFIRMATION_CLINIC_NAME, 'timezone' => $timezone]);
    $startsAt = CarbonImmutable::parse($localStart, $timezone)->utc();

    $model = Appointment::factory()->create([
        'clinic_id' => $clinic->id,
        'client_id' => User::factory()->create(['clinic_id' => $clinic->id])->id,
        'starts_at' => $startsAt,
        'ends_at' => $startsAt->addHour(),
        ...$appointment,
    ]);

    $token = Str::random(64);
    AppointmentReminder::factory()->sent()->create([
        'appointment_id' => $model->id,
        'token_hash' => hash('sha256', $token),
    ]);

    return [$model, $token];
}

function publicConfirmationCall(string $method, ?string $token): TestResponse
{
    $payload = $token === null ? [] : ['token' => $token];

    return $method === 'GET'
        ? test()->getJson(PUBLIC_CONFIRMATION_URL.($token === null ? '' : '?'.http_build_query($payload)))
        : test()->postJson(PUBLIC_CONFIRMATION_URL, $payload);
}

/**
 * @return array<string, mixed>
 */
function publicConfirmationSnapshot(Appointment $appointment): array
{
    return [
        'row' => Appointment::query()->withoutGlobalScopes()->findOrFail($appointment->id)->getAttributes(),
        'activities' => Activity::query()->where('subject_id', $appointment->id)->count(),
    ];
}

it('mostra o resumo do atendimento pendente no fuso da clínica, sem dados da paciente e sem alterar nada', function (string $timezone, string $expectedStartsAt): void {
    [$appointment, $token] = publicConfirmationLink(timezone: $timezone);
    $before = publicConfirmationSnapshot($appointment);

    publicConfirmationCall('GET', $token)->assertOk()->assertExactJson(['data' => [
        'status' => 'pending',
        'starts_at' => $expectedStartsAt,
        'timezone' => $timezone,
        'clinic' => ['name' => PUBLIC_CONFIRMATION_CLINIC_NAME],
    ]]);

    expect(publicConfirmationSnapshot($appointment))->toBe($before);
})->with([
    'São Paulo' => ['America/Sao_Paulo', '2026-11-04T14:00:00-03:00'],
    'Manaus' => ['America/Manaus', '2026-11-04T14:00:00-04:00'],
]);

it('confirma o atendimento pendente pelo link e registra a paciente como autora', function (): void {
    [$appointment, $token] = publicConfirmationLink();

    publicConfirmationCall('POST', $token)->assertOk()->assertExactJson(['data' => [
        'status' => 'confirmed',
        'starts_at' => '2026-11-04T14:00:00-03:00',
        'timezone' => 'America/Sao_Paulo',
        'clinic' => ['name' => PUBLIC_CONFIRMATION_CLINIC_NAME],
        'already_confirmed' => false,
    ]]);

    $fresh = $appointment->fresh();
    $activity = Activity::query()->where('subject_id', $appointment->id)->latest('id')->firstOrFail();

    expect($fresh->status)->toBe(AppointmentStatus::Confirmed)
        ->and($activity->properties['attributes']['status'])->toBe('confirmed')
        ->and($activity->causer_type)->toBe($appointment->client->getMorphClass())
        ->and($activity->causer_id)->toBe($appointment->client_id);
});

it('repetir a confirmação não é erro: devolve already_confirmed true, sem nova trilha, e a consulta passa a mostrar confirmado', function (): void {
    [$appointment, $token] = publicConfirmationLink();

    publicConfirmationCall('POST', $token)->assertOk();
    $afterFirst = publicConfirmationSnapshot($appointment);

    publicConfirmationCall('POST', $token)->assertOk()
        ->assertJsonPath('data.status', 'confirmed')
        ->assertJsonPath('data.already_confirmed', true);

    publicConfirmationCall('GET', $token)->assertOk()->assertExactJson(['data' => [
        'status' => 'confirmed',
        'starts_at' => '2026-11-04T14:00:00-03:00',
        'timezone' => 'America/Sao_Paulo',
        'clinic' => ['name' => PUBLIC_CONFIRMATION_CLINIC_NAME],
    ]]);

    expect(publicConfirmationSnapshot($appointment))->toBe($afterFirst);
});

it('recusa o link com o código e a mensagem do contrato, sem alterar o atendimento', function (string $method, Closure $scenario, string $code, string $message): void {
    [$appointment, $token] = $scenario();
    $before = publicConfirmationSnapshot($appointment);

    publicConfirmationCall($method, $token)->assertUnprocessable()->assertExactJson([
        'error' => true,
        'code' => $code,
        'message' => $message,
    ]);

    expect(publicConfirmationSnapshot($appointment))->toBe($before);
})->with(['GET', 'POST'])->with([
    'token desconhecido' => [
        fn (): array => [publicConfirmationLink()[0], Str::random(64)],
        'CONFIRMATION_LINK_INVALID', PUBLIC_CONFIRMATION_LINK_INVALID_MESSAGE,
    ],
    'token adulterado no último caractere' => [
        function (): array {
            [$appointment, $token] = publicConfirmationLink();

            return [$appointment, substr($token, 0, -1).(str_ends_with($token, 'a') ? 'b' : 'a')];
        },
        'CONFIRMATION_LINK_INVALID', PUBLIC_CONFIRMATION_LINK_INVALID_MESSAGE,
    ],
    'atendimento cancelado ainda no futuro' => [
        fn (): array => publicConfirmationLink(['status' => AppointmentStatus::Cancelled, 'cancelled_at' => now()]),
        'CONFIRMATION_APPOINTMENT_CANCELLED', PUBLIC_CONFIRMATION_CANCELLED_MESSAGE,
    ],
    'atendimento cancelado com o horário já passado' => [
        fn (): array => publicConfirmationLink(['status' => AppointmentStatus::Cancelled, 'cancelled_at' => now()], localStart: '2026-11-02 14:00:00'),
        'CONFIRMATION_APPOINTMENT_CANCELLED', PUBLIC_CONFIRMATION_CANCELLED_MESSAGE,
    ],
    'pendente exatamente no horário de início' => [
        fn (): array => publicConfirmationLink(localStart: '2026-11-03 10:00:00'),
        'CONFIRMATION_LINK_EXPIRED', PUBLIC_CONFIRMATION_EXPIRED_MESSAGE,
    ],
    'pendente em revisão pela clínica' => [
        fn (): array => publicConfirmationLink(['review_reason' => PUBLIC_CONFIRMATION_REVIEW_REASON]),
        'CONFIRMATION_UNDER_REVIEW', PUBLIC_CONFIRMATION_UNDER_REVIEW_MESSAGE,
    ],
    'pendente em revisão com o horário já passado' => [
        fn (): array => publicConfirmationLink(['review_reason' => PUBLIC_CONFIRMATION_REVIEW_REASON], localStart: '2026-11-02 14:00:00'),
        'CONFIRMATION_LINK_EXPIRED', PUBLIC_CONFIRMATION_EXPIRED_MESSAGE,
    ],
    'em atendimento' => [
        fn (): array => publicConfirmationLink(['status' => AppointmentStatus::InProgress]),
        'CONFIRMATION_LINK_EXPIRED', PUBLIC_CONFIRMATION_EXPIRED_MESSAGE,
    ],
    'concluído' => [
        fn (): array => publicConfirmationLink(['status' => AppointmentStatus::Completed]),
        'CONFIRMATION_LINK_EXPIRED', PUBLIC_CONFIRMATION_EXPIRED_MESSAGE,
    ],
    'falta registrada' => [
        fn (): array => publicConfirmationLink(['status' => AppointmentStatus::NoShow]),
        'CONFIRMATION_LINK_EXPIRED', PUBLIC_CONFIRMATION_EXPIRED_MESSAGE,
    ],
]);

it('responde confirmado, e não expirado, quando o atendimento já confirmado passou do horário', function (string $method): void {
    [, $token] = publicConfirmationLink(['status' => AppointmentStatus::Confirmed], localStart: '2026-11-02 14:00:00');

    publicConfirmationCall($method, $token)->assertOk()
        ->assertJsonPath('data.status', 'confirmed')
        ->assertJsonPath('data.starts_at', '2026-11-02T14:00:00-03:00');
})->with(['GET', 'POST']);

it('devolve erro de validação em details.token quando o token falta ou passa de 128 caracteres', function (string $method, ?string $token): void {
    publicConfirmationCall($method, $token)->assertUnprocessable()
        ->assertJsonPath('error', true)
        ->assertJsonPath('code', 'VALIDATION_ERROR')
        ->assertJsonValidationErrors('token', 'details');
})->with(['GET', 'POST'])->with([
    'ausente' => [null],
    'com 129 caracteres' => [str_repeat('a', 129)],
]);

it('atende o link mesmo com alguém de outra clínica logado no navegador, mantendo a paciente como autora', function (): void {
    [$appointment, $token] = publicConfirmationLink();

    $otherClinic = Clinic::factory()->create();
    app(PermissionRegistrar::class)->setPermissionsTeamId($otherClinic->id);
    $foreignStaff = User::factory()->create(['clinic_id' => $otherClinic->id]);
    $foreignStaff->assignRole('receptionist');
    Passport::actingAs($foreignStaff);

    publicConfirmationCall('GET', $token)->assertOk()->assertJsonPath('data.status', 'pending');
    publicConfirmationCall('POST', $token)->assertOk()->assertJsonPath('data.already_confirmed', false);

    $activity = Activity::query()->where('subject_id', $appointment->id)->latest('id')->firstOrFail();

    expect($appointment->fresh()->status)->toBe(AppointmentStatus::Confirmed)
        ->and($activity->causer_id)->toBe($appointment->client_id);
});

it('não deixa a marca de uma clínica alcançar o atendimento de outra clínica', function (string $method): void {
    [$ownAppointment] = publicConfirmationLink();
    $foreignAppointment = Appointment::factory()->create([
        'starts_at' => $ownAppointment->starts_at,
        'ends_at' => $ownAppointment->ends_at,
    ]);
    $token = Str::random(64);

    AppointmentReminder::query()->create([
        'clinic_id' => $ownAppointment->clinic_id,
        'appointment_id' => $foreignAppointment->id,
        'status' => AppointmentReminderStatus::Sent,
        'token_hash' => hash('sha256', $token),
        'sent_at' => now(),
    ]);
    $before = publicConfirmationSnapshot($foreignAppointment);

    publicConfirmationCall($method, $token)->assertUnprocessable()
        ->assertJsonPath('code', 'CONFIRMATION_LINK_INVALID')
        ->assertJsonMissingPath('data');

    expect(publicConfirmationSnapshot($foreignAppointment))->toBe($before);
})->with(['GET', 'POST']);

it('limita as tentativas por token no link de confirmação e abre outro balde para outro token', function (): void {
    config(['auth.credential_throttle.exchange_per_token_hour' => 3]);
    [, $token] = publicConfirmationLink();
    $ip = '203.0.113.90';

    foreach (range(1, 3) as $_) {
        test()->withServerVariables(['REMOTE_ADDR' => $ip])->getJson(PUBLIC_CONFIRMATION_URL.'?token='.$token)->assertOk();
    }

    $throttled = test()->withServerVariables(['REMOTE_ADDR' => $ip])->postJson(PUBLIC_CONFIRMATION_URL, ['token' => $token])
        ->assertStatus(429);

    expect($throttled->json('code'))->toBe('TOO_MANY_REQUESTS');

    test()->withServerVariables(['REMOTE_ADDR' => $ip])->getJson(PUBLIC_CONFIRMATION_URL.'?token='.Str::random(64))
        ->assertUnprocessable();
});
