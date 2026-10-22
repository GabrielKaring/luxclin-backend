<?php

declare(strict_types=1);

use App\Enums\AppointmentStatus;
use App\Enums\InvitationContext;
use App\Models\Appointment;
use App\Models\Clinic;
use App\Models\DataSubjectRequest;
use App\Models\Procedure;
use App\Models\User;
use App\Repositories\Contracts\InvitationTokenRepositoryInterface;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Laravel\Passport\Passport;
use Spatie\Activitylog\Models\Activity;
use Spatie\Permission\PermissionRegistrar;
use Tests\Support\PassportProxyClient;

uses(RefreshDatabase::class);

const CLIENT_DELETE_PASSWORD = 'SenhaAtual@2026';

const CLIENT_DELETE_CPF = '52998224725';

function clientDeleteMember(Clinic $clinic, string $role, array $attributes = []): User
{
    app(PermissionRegistrar::class)->setPermissionsTeamId($clinic->id);

    $user = User::factory()->create(['clinic_id' => $clinic->id, 'is_active' => true, ...$attributes]);
    $user->assignRole($role);

    return $user;
}

function clientDeletePatient(Clinic $clinic, array $attributes = []): User
{
    return clientDeleteMember($clinic, 'client', [
        'name' => 'Ana Paciente',
        'cpf' => CLIENT_DELETE_CPF,
        'birth_date' => '1990-01-01',
        'phone' => '48999990000',
        'gender' => 'female',
        'is_active' => false,
        ...$attributes,
    ]);
}

function clientDeleteAppointment(User $client, AppointmentStatus $status, CarbonImmutable $startsAt): Appointment
{
    $clinicId = $client->clinic_id;

    return Appointment::factory()->create([
        'clinic_id' => $clinicId,
        'client_id' => $client->id,
        'professional_id' => clientDeleteMember(Clinic::query()->findOrFail($clinicId), 'professional', ['name' => 'Bruno Profissional'])->id,
        'procedure_id' => Procedure::factory()->create(['clinic_id' => $clinicId])->id,
        'starts_at' => $startsAt,
        'ends_at' => $startsAt->addHour(),
        'status' => $status,
    ]);
}

function clientDeletePendingRequest(User $client): DataSubjectRequest
{
    return DataSubjectRequest::factory()->create(['clinic_id' => $client->clinic_id, 'client_id' => $client->id]);
}

function clientDeleteAs(User $actor, string $clientId): TestResponse
{
    Passport::actingAs($actor);

    return test()->deleteJson("/api/v1/clients/{$clientId}/account");
}

beforeEach(function (): void {
    Carbon::setTestNow('2026-10-22 10:00:00');

    $this->clinic = Clinic::factory()->create();
    $this->admin = clientDeleteMember($this->clinic, 'admin');
});

describe('DELETE /api/v1/clients/{client}/account — exclusão aceita', function (): void {
    it('responde 204 sem corpo, exclui logicamente e registra a exclusão na trilha com quem excluiu', function (): void {
        $client = clientDeletePatient($this->clinic);

        $response = clientDeleteAs($this->admin, $client->id)->assertNoContent();

        $activity = Activity::query()
            ->where('subject_type', $client->getMorphClass())
            ->where('subject_id', $client->id)
            ->where('event', 'deleted')
            ->sole();

        expect($response->getContent())->toBe('')
            ->and(User::withTrashed()->find($client->id)->trashed())->toBeTrue()
            ->and($activity->causer_id)->toBe($this->admin->id);
    });

    it('exclui quando o que resta é passado ou não está mais aberto', function (AppointmentStatus $status, string $startsAt): void {
        $client = clientDeletePatient($this->clinic);
        clientDeleteAppointment($client, $status, CarbonImmutable::parse($startsAt));

        clientDeleteAs($this->admin, $client->id)->assertNoContent();
    })->with([
        'pendente que já começou' => [AppointmentStatus::Pending, '2026-10-22 09:59:00'],
        'confirmado passado' => [AppointmentStatus::Confirmed, '2026-10-01 10:00:00'],
        'cancelado futuro' => [AppointmentStatus::Cancelled, '2026-10-23 10:00:00'],
        'em andamento futuro' => [AppointmentStatus::InProgress, '2026-10-23 10:00:00'],
        'não compareceu futuro' => [AppointmentStatus::NoShow, '2026-10-23 10:00:00'],
    ]);

    it('exclui o paciente cujas solicitações LGPD já foram atendidas', function (): void {
        $client = clientDeletePatient($this->clinic);
        DataSubjectRequest::factory()->deletion()->completed()->create(['clinic_id' => $this->clinic->id, 'client_id' => $client->id]);

        clientDeleteAs($this->admin, $client->id)->assertNoContent();

        expect(User::withTrashed()->find($client->id)->trashed())->toBeTrue();
    });

    it('revoga as sessões e descarta os links pendentes do paciente, que não renova nem entra no portal', function (): void {
        PassportProxyClient::configure();
        $client = clientDeletePatient($this->clinic, ['email' => 'ana@email.com', 'password' => CLIENT_DELETE_PASSWORD, 'is_active' => true]);

        app('auth')->forgetGuards();
        $refreshToken = test()->postJson('/api/v1/auth/login', ['email' => 'ana@email.com', 'password' => CLIENT_DELETE_PASSWORD])
            ->assertOk()
            ->json('data.refresh_token');

        $client->forceFill(['is_active' => false])->save();
        app(InvitationTokenRepositoryInterface::class)->store($client->id, InvitationContext::PASSWORD_RESET, 'link-de-senha', now()->addMinutes(15));

        clientDeleteAs($this->admin, $client->id)->assertNoContent();

        expect(DB::table('oauth_access_tokens')->where('user_id', $client->id)->where('revoked', false)->exists())->toBeFalse()
            ->and(DB::table('invitation_tokens')->where('user_id', $client->id)->whereNull('used_at')->exists())->toBeFalse();

        app('auth')->forgetGuards();

        test()->postJson('/api/v1/auth/refresh', ['refresh_token' => $refreshToken])
            ->assertUnauthorized()
            ->assertJsonPath('code', 'INVALID_CREDENTIALS');

        test()->postJson('/api/v1/auth/login', ['email' => 'ana@email.com', 'password' => CLIENT_DELETE_PASSWORD])
            ->assertUnauthorized()
            ->assertJsonPath('code', 'INVALID_CREDENTIALS');
    });

    it('tira o paciente excluído de Clientes e mantém o CPF ocupado para um novo cadastro', function (): void {
        $client = clientDeletePatient($this->clinic);
        Passport::actingAs($this->admin);

        $listed = fn (): array => collect($this->getJson('/api/v1/clients?active=false')->assertOk()->json('data'))->pluck('id')->all();

        expect($listed())->toBe([$client->id]);

        $this->deleteJson("/api/v1/clients/{$client->id}/account")->assertNoContent();

        expect($listed())->toBe([]);

        $this->postJson('/api/v1/clients', [
            'full_name' => 'Ana Recadastrada',
            'cpf' => '529.982.247-25',
            'birth_date' => '1990-01-01',
            'phone' => '48999990000',
            'gender' => 'female',
        ])
            ->assertConflict()
            ->assertJsonPath('code', 'RESOURCE_CONFLICT')
            ->assertJsonPath('message', 'Já existe um cliente com este CPF nesta clínica.');
    });

    it('mantém o nome do paciente excluído no detalhe do agendamento passado dele', function (): void {
        $client = clientDeletePatient($this->clinic);
        $appointment = clientDeleteAppointment($client, AppointmentStatus::Completed, CarbonImmutable::parse('2026-10-01 10:00:00'));

        clientDeleteAs($this->admin, $client->id)->assertNoContent();

        $this->getJson("/api/v1/appointments/{$appointment->id}")
            ->assertOk()
            ->assertJsonPath('data.client', ['id' => $client->id, 'name' => 'Ana Paciente']);
    });
});

describe('DELETE /api/v1/clients/{client}/account — exclusão recusada', function (): void {
    it('pede para inativar antes o paciente ativo, mesmo com agendamento pela frente, e não exclui', function (): void {
        $client = clientDeletePatient($this->clinic, ['is_active' => true]);
        clientDeleteAppointment($client, AppointmentStatus::Pending, CarbonImmutable::parse('2026-10-23 10:00:00'));

        clientDeleteAs($this->admin, $client->id)
            ->assertConflict()
            ->assertJsonPath('code', 'RESOURCE_CONFLICT')
            ->assertJsonPath('message', 'Inative o paciente antes de excluí-lo.');

        expect(User::query()->find($client->id))->not->toBeNull();
    });

    it('responde 409 e não exclui o paciente com agendamento pendente ou confirmado que ainda vai começar', function (AppointmentStatus $status): void {
        $client = clientDeletePatient($this->clinic);
        clientDeleteAppointment($client, $status, CarbonImmutable::parse('2026-10-22 10:01:00'));

        clientDeleteAs($this->admin, $client->id)
            ->assertConflict()
            ->assertJsonPath('code', 'RESOURCE_CONFLICT')
            ->assertJsonPath('message', 'O paciente tem agendamento futuro; cancele antes de excluir.');

        expect(User::query()->find($client->id))->not->toBeNull();
    })->with([AppointmentStatus::Pending, AppointmentStatus::Confirmed]);

    it('responde 409 e não exclui o paciente com solicitação LGPD pendente, do titular ou registrada pela clínica', function (Closure $requestFor): void {
        $client = clientDeletePatient($this->clinic);
        $requestFor($client, $this->admin);

        clientDeleteAs($this->admin, $client->id)
            ->assertConflict()
            ->assertJsonPath('code', 'RESOURCE_CONFLICT')
            ->assertJsonPath('message', 'O paciente tem solicitação LGPD pendente; atenda antes de excluir.');

        expect(User::query()->find($client->id))->not->toBeNull();
    })->with([
        'exportação do titular' => [fn (User $client): DataSubjectRequest => clientDeletePendingRequest($client)],
        'exclusão registrada pela clínica' => [fn (User $client, User $admin): DataSubjectRequest => DataSubjectRequest::factory()->deletion()->registeredByClinic($admin)->create(['clinic_id' => $client->clinic_id, 'client_id' => $client->id])],
    ]);

    it('recusa pelo motivo anterior quando o paciente com solicitação LGPD pendente também está ativo ou tem agendamento futuro', function (array $attributes, bool $withFutureAppointment, string $message): void {
        $client = clientDeletePatient($this->clinic, $attributes);
        clientDeletePendingRequest($client);

        if ($withFutureAppointment) {
            clientDeleteAppointment($client, AppointmentStatus::Confirmed, CarbonImmutable::parse('2026-10-23 10:00:00'));
        }

        clientDeleteAs($this->admin, $client->id)
            ->assertConflict()
            ->assertJsonPath('message', $message);
    })->with([
        'ativo' => [['is_active' => true], false, 'Inative o paciente antes de excluí-lo.'],
        'agendamento futuro' => [[], true, 'O paciente tem agendamento futuro; cancele antes de excluir.'],
    ]);

    it('responde 404 para paciente de outra clínica ou inexistente, sem excluir ninguém', function (Closure $targetOf): void {
        $targetId = $targetOf();

        clientDeleteAs($this->admin, $targetId)
            ->assertNotFound()
            ->assertJsonPath('code', 'NOT_FOUND');

        expect(User::onlyTrashed()->exists())->toBeFalse();
    })->with([
        'outra clínica' => [fn (): string => clientDeletePatient(Clinic::factory()->create())->id],
        'outra clínica com solicitação LGPD pendente' => [fn (): string => clientDeletePendingRequest(clientDeletePatient(Clinic::factory()->create()))->client_id],
        'inexistente' => [fn (): string => (string) Str::uuid()],
    ]);

    it('responde 403 a quem não tem patients.delete e não exclui', function (): void {
        $client = clientDeletePatient($this->clinic);

        clientDeleteAs(clientDeleteMember($this->clinic, 'receptionist'), $client->id)
            ->assertForbidden()
            ->assertJsonPath('code', 'FORBIDDEN');

        expect(User::query()->find($client->id))->not->toBeNull();
    });
});
