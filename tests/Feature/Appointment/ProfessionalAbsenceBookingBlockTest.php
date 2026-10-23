<?php

declare(strict_types=1);

use App\Enums\AppointmentStatus;
use App\Models\Appointment;
use App\Models\Clinic;
use App\Models\MaintenanceWindow;
use App\Models\Procedure;
use App\Models\ProfessionalAbsence;
use App\Models\Room;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Testing\TestResponse;
use Laravel\Passport\Passport;
use Spatie\Permission\PermissionRegistrar;

uses(RefreshDatabase::class);

const ABSENCE_BLOCK_TIMEZONE = 'America/Sao_Paulo';
const ABSENCE_BLOCK_MESSAGE = 'O profissional estará ausente no período escolhido.';

function absenceBlockLocal(string $time): Carbon
{
    return Carbon::parse("2026-09-10 {$time}", ABSENCE_BLOCK_TIMEZONE)->utc();
}

function absenceBlockMember(Clinic $clinic, string $role): User
{
    app(PermissionRegistrar::class)->setPermissionsTeamId($clinic->id);

    $user = User::factory()->create(['clinic_id' => $clinic->id, 'is_active' => true]);
    $user->assignRole($role);

    return $user;
}

function absenceBlockAbsence(User $professional, string $clinicId, string $from, string $to): ProfessionalAbsence
{
    return ProfessionalAbsence::factory()->create([
        'user_id' => $professional->id,
        'clinic_id' => $clinicId,
        'starts_at' => absenceBlockLocal($from),
        'ends_at' => absenceBlockLocal($to),
    ]);
}

function absenceBlockAppointment(User $professional, string $time, ?Procedure $procedure = null): Appointment
{
    $test = test();
    $procedure ??= $test->procedure;
    $start = absenceBlockLocal($time);

    return Appointment::factory()->create([
        'clinic_id' => $test->clinic->id,
        'client_id' => $test->client->id,
        'professional_id' => $professional->id,
        'procedure_id' => $procedure->id,
        'room_id' => $test->room->id,
        'starts_at' => $start,
        'ends_at' => $start->copy()->addMinutes($procedure->duration_minutes),
        'status' => AppointmentStatus::Confirmed,
        'notes' => null,
    ]);
}

function absenceBlockReceptionPost(string $time, ?User $professional = null): TestResponse
{
    $test = test();

    Passport::actingAs($test->receptionist);

    return $test->postJson('/api/v1/appointments', [
        'client_id' => $test->client->id,
        'professional_id' => ($professional ?? $test->professional)->id,
        'procedure_id' => $test->procedure->id,
        'room_id' => $test->room->id,
        'starts_at' => "2026-09-10T{$time}",
    ]);
}

function absenceBlockPortalPost(string $time): TestResponse
{
    $test = test();

    Passport::actingAs($test->client);

    return $test->postJson('/api/v1/portal/appointments', [
        'professional_id' => $test->professional->id,
        'procedure_id' => $test->procedure->id,
        'starts_at' => "2026-09-10T{$time}",
    ]);
}

function absenceBlockPut(Appointment $appointment, array $overrides = []): TestResponse
{
    $test = test();

    Passport::actingAs($test->receptionist);

    return $test->putJson("/api/v1/appointments/{$appointment->id}", [
        'professional_id' => $appointment->professional_id,
        'procedure_id' => $appointment->procedure_id,
        'room_id' => $appointment->room_id,
        'starts_at' => $appointment->starts_at->copy()->setTimezone(ABSENCE_BLOCK_TIMEZONE)->format('Y-m-d\TH:i:s'),
        ...$overrides,
    ]);
}

function absenceBlockAssertRefused(TestResponse $response, string $field = 'professional_id', string $message = ABSENCE_BLOCK_MESSAGE): void
{
    $response->assertUnprocessable()
        ->assertJsonPath('code', 'VALIDATION_ERROR')
        ->assertJsonPath("details.{$field}", [$message]);

    expect(array_keys($response->json('details')))->toBe([$field]);
}

beforeEach(function (): void {
    Carbon::setTestNow(Carbon::parse('2026-09-09 09:00:00', ABSENCE_BLOCK_TIMEZONE)->utc());

    $this->clinic = Clinic::factory()->create(['timezone' => ABSENCE_BLOCK_TIMEZONE]);
    $this->receptionist = absenceBlockMember($this->clinic, 'receptionist');
    $this->client = absenceBlockMember($this->clinic, 'client');
    $this->professional = User::factory()->professional($this->clinic)->create(['is_active' => true]);
    $this->room = Room::factory()->create(['clinic_id' => $this->clinic->id]);
    $this->procedure = Procedure::factory()->create([
        'clinic_id' => $this->clinic->id,
        'duration_minutes' => 60,
        'available_online' => true,
    ]);
    $this->procedure->professionals()->attach($this->professional->id);

    absenceBlockAbsence($this->professional, $this->clinic->id, '13:00:00', '15:00:00');
});

describe('criação sobre ausência do profissional', function (): void {
    it('recusa na recepção o intervalo que cai dentro, cruza o início ou cruza o fim da ausência, sem gravar nem contar como conflito de recurso', function (string $time): void {
        absenceBlockAssertRefused(absenceBlockReceptionPost($time));

        $this->assertDatabaseCount('appointments', 0);
        $this->assertDatabaseCount('conflict_blocked_events', 0);
    })->with([
        'cruzando o início' => '12:30:00',
        'cruzando o fim' => '14:30:00',
    ]);

    it('recusa no portal em starts_at o horário sobre a ausência do único profissional que realiza o procedimento, sem gravar', function (): void {
        absenceBlockAssertRefused(absenceBlockPortalPost('14:30:00'), 'starts_at');

        $this->assertDatabaseCount('appointments', 0);
    });

    it('aceita encostado no início ou no fim da ausência', function (string $time): void {
        absenceBlockReceptionPost($time)->assertCreated();

        $this->assertDatabaseHas('appointments', [
            'professional_id' => $this->professional->id,
            'starts_at' => absenceBlockLocal($time),
        ]);
    })->with([
        'fim no início da ausência' => '12:00:00',
        'início no fim da ausência' => '15:00:00',
    ]);

    it('não barra o colega no horário em que outro profissional está ausente', function (): void {
        $colleague = User::factory()->professional($this->clinic)->create(['is_active' => true]);
        $this->procedure->professionals()->attach($colleague->id);

        absenceBlockReceptionPost('13:30:00', $colleague)->assertCreated();
    });
});

describe('edição de agendamento sobre ausência do profissional', function (): void {
    it('recusa quando a edição leva o agendamento para cima da ausência, sem alterar o gravado', function (Closure $scenario): void {
        [$appointment, $overrides] = $scenario($this);
        $before = $appointment->fresh()->only(['professional_id', 'procedure_id', 'starts_at', 'ends_at']);

        absenceBlockAssertRefused(absenceBlockPut($appointment, $overrides));

        expect($appointment->fresh()->only(['professional_id', 'procedure_id', 'starts_at', 'ends_at']))->toEqual($before);
    })->with([
        'troca para o profissional ausente no mesmo horário' => [function ($test) {
            $colleague = User::factory()->professional($test->clinic)->create(['is_active' => true]);
            $test->procedure->professionals()->attach($colleague->id);

            return [absenceBlockAppointment($colleague, '13:30:00'), ['professional_id' => $test->professional->id]];
        }],
        'mesmo início com procedimento mais longo invadindo a ausência' => [function ($test) {
            $longer = Procedure::factory()->create(['clinic_id' => $test->clinic->id, 'duration_minutes' => 90]);
            $longer->professionals()->attach($test->professional->id);

            return [absenceBlockAppointment($test->professional, '12:00:00'), ['procedure_id' => $longer->id]];
        }],
        'início antecipado para dentro da ausência mantendo o fim' => [function ($test) {
            $longer = Procedure::factory()->create(['clinic_id' => $test->clinic->id, 'duration_minutes' => 120]);
            $longer->professionals()->attach($test->professional->id);

            return [absenceBlockAppointment($test->professional, '15:00:00'), ['procedure_id' => $longer->id, 'starts_at' => '2026-09-10T14:00:00']];
        }],
    ]);

    it('aceita editar sem mudar profissional nem intervalo o agendamento que já caía na ausência lançada depois', function (): void {
        $appointment = absenceBlockAppointment($this->professional, '13:30:00');

        absenceBlockPut($appointment, ['notes' => 'Cliente avisado da ausência'])->assertOk();

        expect($appointment->fresh()->notes)->toBe('Cliente avisado da ausência');
    });
});

describe('precedência da recusa por ausência', function (): void {
    it('cede a inativo e a não realiza, e vence manutenção e conflito de agenda', function (Closure $arrange, Closure $post, string $field, string $message): void {
        $arrange($this);

        absenceBlockAssertRefused($post(), $field, $message);
    })->with([
        'recepção, inativo vence ausência' => [
            fn ($test) => $test->professional->forceFill(['is_active' => false])->save(),
            fn () => absenceBlockReceptionPost('13:30:00'),
            'professional_id', 'O profissional está inativo.',
        ],
        'portal, inativo vence ausência' => [
            fn ($test) => $test->professional->forceFill(['is_active' => false])->save(),
            fn () => absenceBlockPortalPost('13:30:00'),
            'professional_id', 'O profissional está inativo.',
        ],
        'recepção, não realiza vence ausência' => [
            fn ($test) => $test->procedure->professionals()->detach($test->professional->id),
            fn () => absenceBlockReceptionPost('13:30:00'),
            'professional_id', 'O profissional selecionado não realiza este procedimento.',
        ],
        'portal, não realiza vence ausência' => [
            fn ($test) => $test->procedure->professionals()->detach($test->professional->id),
            fn () => absenceBlockPortalPost('13:30:00'),
            'professional_id', 'O profissional selecionado não realiza este procedimento.',
        ],
        'recepção, ausência vence manutenção da sala' => [
            fn ($test) => MaintenanceWindow::factory()->create([
                'clinic_id' => $test->clinic->id,
                'maintainable_type' => Room::class,
                'maintainable_id' => $test->room->id,
                'starts_at' => absenceBlockLocal('13:00:00'),
                'ends_at' => absenceBlockLocal('15:00:00'),
            ]),
            fn () => absenceBlockReceptionPost('13:30:00'),
            'professional_id', ABSENCE_BLOCK_MESSAGE,
        ],
        'recepção, ausência vence o 409 de agenda' => [
            fn ($test) => absenceBlockAppointment($test->professional, '13:30:00'),
            fn () => absenceBlockReceptionPost('13:30:00'),
            'professional_id', ABSENCE_BLOCK_MESSAGE,
        ],
        'portal, ausência vence o horário já ocupado' => [
            fn ($test) => absenceBlockAppointment($test->professional, '13:30:00'),
            fn () => absenceBlockPortalPost('13:30:00'),
            'starts_at', ABSENCE_BLOCK_MESSAGE,
        ],
    ]);
});
