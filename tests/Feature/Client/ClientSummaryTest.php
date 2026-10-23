<?php

declare(strict_types=1);

use App\Enums\AppointmentStatus;
use App\Models\Appointment;
use App\Models\Clinic;
use App\Models\Procedure;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Passport\Passport;
use Spatie\Permission\PermissionRegistrar;

uses(RefreshDatabase::class);

function summaryUserWithRole(string $clinicId, string $role): User
{
    app(PermissionRegistrar::class)->setPermissionsTeamId($clinicId);

    $user = User::factory()->create(['clinic_id' => $clinicId, 'is_active' => true]);
    $user->assignRole($role);

    return $user;
}

function summaryAppointment(User $client, User $professional, AppointmentStatus $status, string $startsAt, float $price = 100.0): Appointment
{
    $start = CarbonImmutable::parse($startsAt, 'UTC');

    return Appointment::factory()->create([
        'clinic_id' => $client->clinic_id,
        'client_id' => $client->id,
        'professional_id' => $professional->id,
        'procedure_id' => Procedure::factory()->create(['clinic_id' => $client->clinic_id])->id,
        'starts_at' => $start,
        'ends_at' => $start->addHour(),
        'status' => $status,
        'price' => $price,
    ]);
}

function summaryInstant(?string $iso): ?string
{
    return $iso === null ? null : CarbonImmutable::parse($iso)->utc()->toIso8601ZuluString();
}

beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse('2030-01-15 10:00:00', 'UTC'));

    $this->clinic = Clinic::factory()->create();
    $this->admin = summaryUserWithRole($this->clinic->id, 'admin');
    $this->professional = summaryUserWithRole($this->clinic->id, 'professional');
    $this->patient = summaryUserWithRole($this->clinic->id, 'client');
});

describe('GET /api/v1/clients/{client}/summary — agregado', function (): void {
    it('devolve zero sessões, sem visita, sem próximo e investimento zero para paciente sem atendimentos, mesmo com outro paciente movimentado', function (): void {
        $other = summaryUserWithRole($this->clinic->id, 'client');
        summaryAppointment($other, $this->professional, AppointmentStatus::Completed, '2030-01-10 09:00:00', 300.0);
        summaryAppointment($other, $this->professional, AppointmentStatus::Pending, '2030-01-20 09:00:00');

        Passport::actingAs($this->admin);

        $data = $this->getJson("/api/v1/clients/{$this->patient->id}/summary")->assertOk()->json('data');

        expect($data['completed_sessions'])->toBe(0)
            ->and($data['first_visit'])->toBeNull()
            ->and($data['last_visit'])->toBeNull()
            ->and($data['next_appointment'])->toBeNull()
            ->and($data['total_investment'])->toBeNumeric()->toEqual(0);
    });

    it('preenche só o próximo agendamento, com o mais cedo entre pendente e confirmado, para paciente só com atendimentos futuros', function (): void {
        summaryAppointment($this->patient, $this->professional, AppointmentStatus::Pending, '2030-02-01 09:00:00', 250.0);
        summaryAppointment($this->patient, $this->professional, AppointmentStatus::Confirmed, '2030-01-16 14:00:00', 180.0);
        summaryAppointment($this->patient, $this->professional, AppointmentStatus::Pending, '2030-01-20 09:00:00', 90.0);

        Passport::actingAs($this->admin);

        $data = $this->getJson("/api/v1/clients/{$this->patient->id}/summary")->assertOk()->json('data');

        expect($data['completed_sessions'])->toBe(0)
            ->and($data['first_visit'])->toBeNull()
            ->and($data['last_visit'])->toBeNull()
            ->and(summaryInstant($data['next_appointment']))->toBe('2030-01-16T14:00:00Z')
            ->and($data['total_investment'])->toBeNumeric()->toEqual(0);
    });

    it('conta as sessões concluídas, aponta a mais antiga como primeira visita e a mais recente como última, e soma os preços para paciente só com concluídos', function (): void {
        summaryAppointment($this->patient, $this->professional, AppointmentStatus::Completed, '2029-12-20 11:00:00', 369.5);
        summaryAppointment($this->patient, $this->professional, AppointmentStatus::Completed, '2030-01-08 16:30:00', 200.0);
        summaryAppointment($this->patient, $this->professional, AppointmentStatus::Completed, '2029-11-03 09:00:00', 150.25);

        Passport::actingAs($this->admin);

        $data = $this->getJson("/api/v1/clients/{$this->patient->id}/summary")->assertOk()->json('data');

        expect($data['completed_sessions'])->toBe(3)
            ->and($data['first_visit'])->toBe('2029-11-03T09:00:00.000000Z')
            ->and(summaryInstant($data['last_visit']))->toBe('2030-01-08T16:30:00Z')
            ->and($data['next_appointment'])->toBeNull()
            ->and($data['total_investment'])->toEqual(719.75);
    });

    it('ignora no próximo agendamento o cancelado, a falta, o em andamento, o concluído futuro e o pendente ou confirmado já passado', function (): void {
        summaryAppointment($this->patient, $this->professional, AppointmentStatus::Pending, '2030-01-14 09:00:00');
        summaryAppointment($this->patient, $this->professional, AppointmentStatus::Confirmed, '2030-01-15 09:00:00');
        summaryAppointment($this->patient, $this->professional, AppointmentStatus::Cancelled, '2030-01-15 11:00:00');
        summaryAppointment($this->patient, $this->professional, AppointmentStatus::NoShow, '2030-01-15 12:00:00');
        summaryAppointment($this->patient, $this->professional, AppointmentStatus::InProgress, '2030-01-15 13:00:00');
        summaryAppointment($this->patient, $this->professional, AppointmentStatus::Completed, '2030-01-15 14:00:00');
        summaryAppointment($this->patient, $this->professional, AppointmentStatus::Pending, '2030-01-22 09:00:00');

        Passport::actingAs($this->admin);

        $this->getJson("/api/v1/clients/{$this->patient->id}/summary")
            ->assertOk()
            ->assertJsonPath('data.next_appointment', fn (?string $iso): bool => summaryInstant($iso) === '2030-01-22T09:00:00Z');
    });

    it('deixa fora das sessões, da última visita e do investimento os atendimentos cancelados, faltas e em andamento, mesmo com preço', function (): void {
        summaryAppointment($this->patient, $this->professional, AppointmentStatus::Completed, '2029-12-01 09:00:00', 400.0);
        summaryAppointment($this->patient, $this->professional, AppointmentStatus::Cancelled, '2030-01-05 09:00:00', 1000.0);
        summaryAppointment($this->patient, $this->professional, AppointmentStatus::NoShow, '2030-01-06 09:00:00', 2000.0);
        summaryAppointment($this->patient, $this->professional, AppointmentStatus::InProgress, '2030-01-07 09:00:00', 3000.0);

        Passport::actingAs($this->admin);

        $data = $this->getJson("/api/v1/clients/{$this->patient->id}/summary")->assertOk()->json('data');

        expect($data['completed_sessions'])->toBe(1)
            ->and(summaryInstant($data['last_visit']))->toBe('2029-12-01T09:00:00Z')
            ->and($data['total_investment'])->toEqual(400);
    });

    it('usa como primeira visita o concluído mais antigo, ignorando atendimentos anteriores em outros status, o concluído excluído e o de outro paciente', function (): void {
        summaryAppointment($this->patient, $this->professional, AppointmentStatus::Cancelled, '2029-06-01 09:00:00');
        summaryAppointment($this->patient, $this->professional, AppointmentStatus::NoShow, '2029-06-02 09:00:00');
        summaryAppointment($this->patient, $this->professional, AppointmentStatus::InProgress, '2029-06-03 09:00:00');
        summaryAppointment($this->patient, $this->professional, AppointmentStatus::Pending, '2029-06-04 09:00:00');
        summaryAppointment($this->patient, $this->professional, AppointmentStatus::Confirmed, '2029-06-05 09:00:00');
        summaryAppointment($this->patient, $this->professional, AppointmentStatus::Completed, '2029-05-01 09:00:00')->delete();
        summaryAppointment(summaryUserWithRole($this->clinic->id, 'client'), $this->professional, AppointmentStatus::Completed, '2029-04-01 09:00:00');
        summaryAppointment($this->patient, $this->professional, AppointmentStatus::Completed, '2029-12-20 11:00:00');
        summaryAppointment($this->patient, $this->professional, AppointmentStatus::Completed, '2029-09-10 14:15:00');

        Passport::actingAs($this->admin);

        $this->getJson("/api/v1/clients/{$this->patient->id}/summary")
            ->assertOk()
            ->assertJsonPath('data.first_visit', '2029-09-10T14:15:00.000000Z');
    });

    it('desconsidera atendimentos excluídos em todos os campos', function (): void {
        summaryAppointment($this->patient, $this->professional, AppointmentStatus::Completed, '2029-12-01 09:00:00', 400.0);
        summaryAppointment($this->patient, $this->professional, AppointmentStatus::Pending, '2030-01-25 09:00:00');
        summaryAppointment($this->patient, $this->professional, AppointmentStatus::Completed, '2030-01-10 09:00:00', 900.0)->delete();
        summaryAppointment($this->patient, $this->professional, AppointmentStatus::Confirmed, '2030-01-16 09:00:00')->delete();

        Passport::actingAs($this->admin);

        $data = $this->getJson("/api/v1/clients/{$this->patient->id}/summary")->assertOk()->json('data');

        expect($data['completed_sessions'])->toBe(1)
            ->and(summaryInstant($data['last_visit']))->toBe('2029-12-01T09:00:00Z')
            ->and(summaryInstant($data['next_appointment']))->toBe('2030-01-25T09:00:00Z')
            ->and($data['total_investment'])->toEqual(400);
    });
});

describe('GET /api/v1/clients/{client}/summary — acesso', function (): void {
    it('responde 404 no envelope de erro padrão', function (Closure $scenario): void {
        [$actor, $target] = $scenario->call($this);

        Passport::actingAs($actor);

        $this->getJson("/api/v1/clients/{$target->id}/summary")
            ->assertNotFound()
            ->assertJsonPath('error', true)
            ->assertJsonPath('code', 'NOT_FOUND')
            ->assertJsonPath('message', 'Recurso não encontrado.');
    })->with([
        'paciente de outra clínica' => [function (): array {
            return [$this->admin, summaryUserWithRole(Clinic::factory()->create()->id, 'client')];
        }],
        'profissional que não atendeu o paciente' => [function (): array {
            $colleague = summaryUserWithRole($this->clinic->id, 'professional');
            summaryAppointment($this->patient, $colleague, AppointmentStatus::Completed, '2029-12-01 09:00:00');

            return [$this->professional, $this->patient];
        }],
    ]);
});

describe('GET /api/v1/clients/{client}/summary — investimento por permissão', function (): void {
    beforeEach(function (): void {
        summaryAppointment($this->patient, $this->professional, AppointmentStatus::Completed, '2029-12-01 09:00:00', 400.0);
        summaryAppointment($this->patient, $this->professional, AppointmentStatus::Completed, '2030-01-08 09:00:00', 150.5);
        summaryAppointment($this->patient, $this->professional, AppointmentStatus::Confirmed, '2030-01-20 09:00:00');
    });

    it('anula o investimento, mantendo a chave, para a profissional com os padrões do papel, sem mudar os demais campos', function (): void {
        Passport::actingAs($this->admin);
        $full = $this->getJson("/api/v1/clients/{$this->patient->id}/summary")->assertOk()->json('data');

        Passport::actingAs($this->professional);
        $data = $this->getJson("/api/v1/clients/{$this->patient->id}/summary")->assertOk()->json('data');

        expect($data)->toHaveKey('total_investment')
            ->and($data['total_investment'])->toBeNull()
            ->and(array_diff_key($data, ['total_investment' => true]))->toBe(array_diff_key($full, ['total_investment' => true]))
            ->and($data['completed_sessions'])->toBe(2);
    });

    it('soma o investimento para quem vê o preço do agendamento', function (Closure $actor): void {
        Passport::actingAs($actor->call($this));

        $this->getJson("/api/v1/clients/{$this->patient->id}/summary")
            ->assertOk()
            ->assertJsonPath('data.total_investment', 550.5);
    })->with([
        'recepção' => [fn (): User => summaryUserWithRole($this->clinic->id, 'receptionist')],
        'profissional que também vê os relatórios financeiros' => [fn (): User => $this->professional->givePermissionTo('financial.view-reports')->fresh()],
    ]);
});
