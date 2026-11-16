<?php

declare(strict_types=1);

use App\Enums\AppointmentStatus;
use App\Models\Appointment;
use App\Models\Clinic;
use App\Models\Procedure;
use App\Models\User;
use App\Services\Pdf\Contracts\PdfRendererInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Passport\Passport;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\Support\FakePdfRenderer;

uses(RefreshDatabase::class);

/** CPFs válidos usados nos cenários. */
const CPF_A = '529.982.247-25';
const CPF_B = '111.444.777-35';
const CPF_C = '390.533.447-05';

function makeClient(string $clinicId, array $attrs = []): User
{
    app(PermissionRegistrar::class)->setPermissionsTeamId($clinicId);

    $client = User::factory()->create(array_merge([
        'clinic_id' => $clinicId,
        'cpf' => '52998224725',
        'birth_date' => '1990-01-01',
        'phone' => '48999990000',
        'gender' => 'female',
        'is_active' => true,
    ], $attrs));

    $client->assignRole('client');

    return $client;
}

function attendClient(string $clinicId, string $professionalId, string $clientId, AppointmentStatus $status = AppointmentStatus::Completed): Appointment
{
    return Appointment::factory()->create([
        'clinic_id' => $clinicId,
        'client_id' => $clientId,
        'professional_id' => $professionalId,
        'procedure_id' => Procedure::factory()->create(['clinic_id' => $clinicId])->id,
        'status' => $status,
    ]);
}

beforeEach(function (): void {
    $this->clinic = Clinic::factory()->create();

    app(PermissionRegistrar::class)->setPermissionsTeamId($this->clinic->id);

    $this->admin = User::factory()->create(['clinic_id' => $this->clinic->id, 'is_active' => true]);
    $this->admin->assignRole('admin');

    $this->receptionist = User::factory()->create(['clinic_id' => $this->clinic->id, 'is_active' => true]);
    $this->receptionist->assignRole('receptionist');

    $this->professional = User::factory()->create(['clinic_id' => $this->clinic->id, 'is_active' => true]);
    $this->professional->assignRole('professional');
});

// ─── GET /api/v1/clients ─────────────────────────────────────────────────────

it('GET /api/v1/clients lista ao profissional só quem ele atendeu em andamento ou concluído, uma vez cada, e só na própria clínica', function (): void {
    $completed = makeClient($this->clinic->id, ['name' => 'Ana Concluída', 'cpf' => '52998224725']);
    attendClient($this->clinic->id, $this->professional->id, $completed->id);
    attendClient($this->clinic->id, $this->professional->id, $completed->id);

    $inProgress = makeClient($this->clinic->id, ['name' => 'Bia Em Andamento', 'cpf' => '11144477735']);
    attendClient($this->clinic->id, $this->professional->id, $inProgress->id, AppointmentStatus::InProgress);

    $notAttendedStatuses = [
        '39053344705' => AppointmentStatus::Pending,
        '86288366757' => AppointmentStatus::Confirmed,
        '71428793860' => AppointmentStatus::Cancelled,
        '45317828791' => AppointmentStatus::NoShow,
    ];

    foreach ($notAttendedStatuses as $cpf => $status) {
        $client = makeClient($this->clinic->id, ['name' => "Agendado {$status->value}", 'cpf' => (string) $cpf]);
        attendClient($this->clinic->id, $this->professional->id, $client->id, $status);
    }

    $colleague = User::factory()->create(['clinic_id' => $this->clinic->id, 'is_active' => true]);
    $colleaguesPatient = makeClient($this->clinic->id, ['name' => 'Do Colega', 'cpf' => '93541134780']);
    attendClient($this->clinic->id, $colleague->id, $colleaguesPatient->id);

    $otherClinic = Clinic::factory()->create();
    $elsewhere = makeClient($otherClinic->id, ['name' => 'Aaa Outra Clínica']);
    attendClient($otherClinic->id, $this->professional->id, $elsewhere->id);

    Passport::actingAs($this->professional);

    $response = $this->getJson('/api/v1/clients')->assertOk();

    expect(array_column($response->json('data'), 'id'))->toBe([$completed->id, $inProgress->id])
        ->and($response->json('meta.total'))->toBe(2);
});

it('GET /api/v1/clients lista a clínica inteira para admin, owner e recepcionista, inclusive quem nenhum deles atendeu', function (): void {
    $neverAttended = makeClient($this->clinic->id, ['name' => 'Sem Atendimento']);

    app(PermissionRegistrar::class)->setPermissionsTeamId($this->clinic->id);
    $owner = User::factory()->create(['clinic_id' => $this->clinic->id, 'is_active' => true]);
    $owner->assignRole('owner');

    foreach ([$this->admin, $owner, $this->receptionist] as $actor) {
        Passport::actingAs($actor);

        expect(array_column($this->getJson('/api/v1/clients')->assertOk()->json('data'), 'id'))
            ->toBe([$neverAttended->id]);
    }
});

it('GET /api/v1/clients aplica search e active dentro do recorte de pacientes atendidos do profissional', function (): void {
    $attended = makeClient($this->clinic->id, ['name' => 'Maria Souza', 'cpf' => '52998224725']);
    attendClient($this->clinic->id, $this->professional->id, $attended->id);
    makeClient($this->clinic->id, ['name' => 'Maria Lima', 'cpf' => '11144477735']);

    $attendedInactive = makeClient($this->clinic->id, ['name' => 'João Inativo', 'cpf' => '39053344705', 'phone' => '48911112222', 'is_active' => false]);
    attendClient($this->clinic->id, $this->professional->id, $attendedInactive->id);
    makeClient($this->clinic->id, ['name' => 'José Inativo', 'cpf' => '86288366757', 'phone' => '48911112222', 'is_active' => false]);

    Passport::actingAs($this->professional);

    expect(array_column($this->getJson('/api/v1/clients?search=48999')->assertOk()->json('data'), 'id'))
        ->toBe([$attended->id])
        ->and(array_column($this->getJson('/api/v1/clients?active=0')->assertOk()->json('data'), 'id'))
        ->toBe([$attendedInactive->id]);
});

it('GET /api/v1/clients mascara o CPF do paciente na listagem do profissional', function (): void {
    $client = makeClient($this->clinic->id, ['cpf' => '52998224725']);
    attendClient($this->clinic->id, $this->professional->id, $client->id);

    Passport::actingAs($this->professional);

    $this->getJson('/api/v1/clients')
        ->assertOk()
        ->assertJsonPath('data.0.id', $client->id)
        ->assertJsonPath('data.0.cpf', '***.982.247-**');
});

it('GET /api/v1/clients recorta para os atendidos o papel que perde patients.view e medical-records.full-access e mantém medical-records.view', function (): void {
    $attended = makeClient($this->clinic->id, ['name' => 'Atendida', 'cpf' => '52998224725']);
    attendClient($this->clinic->id, $this->admin->id, $attended->id);
    makeClient($this->clinic->id, ['name' => 'Não Atendida', 'cpf' => '11144477735']);

    Role::query()->where('clinic_id', $this->clinic->id)->where('name', 'admin')->sole()
        ->revokePermissionTo(['patients.view', 'medical-records.full-access']);

    Passport::actingAs($this->admin->fresh());

    expect(array_column($this->getJson('/api/v1/clients')->assertOk()->json('data'), 'id'))
        ->toBe([$attended->id]);
});

it('GET /api/v1/clients/{id}/appointments entrega ao profissional o histórico de quem ele atendeu e nega o paciente que ele não atendeu', function (): void {
    $client = makeClient($this->clinic->id);
    attendClient($this->clinic->id, $this->professional->id, $client->id);
    $notAttended = makeClient($this->clinic->id, ['cpf' => '11144477735']);

    Passport::actingAs($this->professional);

    $this->getJson("/api/v1/clients/{$client->id}/appointments")->assertOk();
    $this->getJson("/api/v1/clients/{$notAttended->id}/appointments")->assertNotFound();
});

it('GET /api/v1/clients não retorna clientes de outra clínica', function (): void {
    $otherClinic = Clinic::factory()->create();
    makeClient($otherClinic->id, ['name' => 'Cliente Externo']);

    Passport::actingAs($this->admin);

    $response = $this->getJson('/api/v1/clients')->assertOk();
    $names = collect($response->json('data'))->pluck('full_name');

    expect($names)->not->toContain('Cliente Externo');
});

it('GET /api/v1/clients busca por nome, por CPF e por telefone ignorando a máscara', function (): void {
    makeClient($this->clinic->id, ['name' => 'Maria Souza', 'cpf' => '52998224725', 'phone' => '(48) 99999-0000']);
    makeClient($this->clinic->id, ['name' => 'João Lima', 'cpf' => '11144477735', 'email' => null, 'phone' => '48911112222']);

    Passport::actingAs($this->admin);

    $byName = $this->getJson('/api/v1/clients?search=Maria')->assertOk();
    $byCpf = $this->getJson('/api/v1/clients?search=111.444')->assertOk();
    $byPhone = $this->getJson('/api/v1/clients?search=48999')->assertOk();

    expect($byName->json('data'))->toHaveCount(1)
        ->and($byName->json('data.0.full_name'))->toBe('Maria Souza')
        ->and($byCpf->json('data'))->toHaveCount(1)
        ->and($byCpf->json('data.0.full_name'))->toBe('João Lima')
        ->and($byPhone->json('data'))->toHaveCount(1)
        ->and($byPhone->json('data.0.full_name'))->toBe('Maria Souza');
});

it('GET /api/v1/clients só acha pelo CPF completo quem vê o CPF mascarado, e mantém a busca parcial por CPF para quem vê a identidade inteira', function (): void {
    $patient = makeClient($this->clinic->id, ['name' => 'Maria Souza', 'cpf' => '52998224725', 'phone' => '48999990000']);
    attendClient($this->clinic->id, $this->professional->id, $patient->id);

    Passport::actingAs($this->professional);

    $ids = fn (string $search): array => array_column($this->getJson('/api/v1/clients?search='.$search)->assertOk()->json('data'), 'id');

    expect($ids('29982247'))->toBe([])
        ->and($ids('52998224725'))->toBe([$patient->id])
        ->and($ids('Souza'))->toBe([$patient->id])
        ->and($ids('99999'))->toBe([$patient->id]);

    Passport::actingAs($this->receptionist);

    expect($ids('29982247'))->toBe([$patient->id]);
});

it('GET /api/v1/clients filtra apenas inativos', function (): void {
    makeClient($this->clinic->id, ['name' => 'Ativo', 'cpf' => '52998224725', 'is_active' => true]);
    makeClient($this->clinic->id, ['name' => 'Inativo', 'cpf' => '11144477735', 'email' => null, 'is_active' => false]);

    Passport::actingAs($this->admin);

    $response = $this->getJson('/api/v1/clients?active=false')->assertOk();
    $names = collect($response->json('data'))->pluck('full_name');

    expect($names)->toContain('Inativo')->and($names)->not->toContain('Ativo');
});

// ─── POST /api/v1/clients ────────────────────────────────────────────────────

it('POST /api/v1/clients cria cliente e atribui papel client', function (): void {
    Passport::actingAs($this->admin);

    $response = $this->postJson('/api/v1/clients', [
        'full_name' => 'Maria Souza',
        'cpf' => CPF_A,
        'birth_date' => '1990-05-20',
        'phone' => '(48) 99999-0000',
        'email' => 'maria@email.com',
        'gender' => 'female',
    ])
        ->assertCreated()
        ->assertJsonPath('data.full_name', 'Maria Souza')
        ->assertJsonPath('data.is_active', true);

    $id = $response->json('data.id');
    $client = User::find($id);

    expect($client->cpf)->toBe('52998224725')
        ->and($client->hasRole('client'))->toBeTrue();
});

it('POST /api/v1/clients retorna 409 para CPF duplicado na mesma clínica', function (): void {
    makeClient($this->clinic->id, ['cpf' => '52998224725']);

    Passport::actingAs($this->admin);

    $this->postJson('/api/v1/clients', [
        'full_name' => 'Duplicado',
        'cpf' => CPF_A,
        'birth_date' => '1990-05-20',
        'phone' => '48999990000',
        'gender' => 'female',
    ])
        ->assertStatus(409)
        ->assertJsonPath('code', 'RESOURCE_CONFLICT')
        ->assertJsonMissingPath('conflict');
});

it('POST /api/v1/clients retorna 422 (não 500) para e-mail de cliente excluído', function (): void {
    $deleted = makeClient($this->clinic->id, ['cpf' => '11144477735', 'email' => 'reuso@email.com']);
    $deleted->delete();

    Passport::actingAs($this->admin);

    $this->postJson('/api/v1/clients', [
        'full_name' => 'Novo Cliente',
        'cpf' => CPF_A,
        'birth_date' => '1990-05-20',
        'phone' => '48999990000',
        'email' => 'reuso@email.com',
        'gender' => 'female',
    ])
        ->assertStatus(422)
        ->assertJsonPath('details.email', ['Este e-mail já está em uso.']);
});

describe('CPF de cliente excluído', function (): void {
    beforeEach(function (): void {
        $this->deleted = makeClient($this->clinic->id, ['cpf' => '52998224725', 'is_active' => false]);

        Passport::actingAs($this->admin);

        $this->deleteJson("/api/v1/clients/{$this->deleted->id}/account")->assertNoContent();
    });

    it('POST /api/v1/clients cria uma ficha nova com o CPF de cliente excluído, sem reaproveitar a excluída', function (): void {
        $response = $this->postJson('/api/v1/clients', [
            'full_name' => 'Maria Recadastrada',
            'cpf' => CPF_A,
            'birth_date' => '1990-05-20',
            'phone' => '48999990000',
            'gender' => 'female',
        ])->assertCreated();

        $created = User::query()->findOrFail($response->json('data.id'));

        expect($created->id)->not->toBe($this->deleted->id)
            ->and($created->cpf)->toBe('52998224725')
            ->and($created->clinic_id)->toBe($this->clinic->id)
            ->and(User::withTrashed()->findOrFail($this->deleted->id)->trashed())->toBeTrue();
    });

    it('PUT /api/v1/clients/{id} troca o CPF de outro cliente para o de cliente excluído', function (): void {
        $other = makeClient($this->clinic->id, ['cpf' => '11144477735']);

        $this->putJson("/api/v1/clients/{$other->id}", [
            'full_name' => 'Outra Cliente',
            'cpf' => CPF_A,
            'birth_date' => '1990-05-20',
            'phone' => '48999990000',
            'gender' => 'female',
        ])->assertOk();

        expect($other->fresh()->cpf)->toBe('52998224725');
    });
});

it('POST /api/v1/clients retorna 409 para o CPF de cliente inativo da clínica', function (): void {
    makeClient($this->clinic->id, ['cpf' => '52998224725', 'is_active' => false]);

    Passport::actingAs($this->admin);

    $this->postJson('/api/v1/clients', [
        'full_name' => 'Duplicado do Inativo',
        'cpf' => CPF_A,
        'birth_date' => '1990-05-20',
        'phone' => '48999990000',
        'gender' => 'female',
    ])
        ->assertStatus(409)
        ->assertJsonPath('code', 'RESOURCE_CONFLICT')
        ->assertJsonPath('message', 'Já existe um cliente com este CPF nesta clínica.');
});

it('POST /api/v1/clients retorna 422 para CPF inválido', function (): void {
    Passport::actingAs($this->admin);

    $this->postJson('/api/v1/clients', [
        'full_name' => 'CPF Inválido',
        'cpf' => '111.111.111-11',
        'birth_date' => '1990-05-20',
        'phone' => '48999990000',
        'gender' => 'female',
    ])->assertStatus(422)->assertJsonPath('details.cpf', ['O cpf informado não é um CPF válido.']);
});

it('POST /api/v1/clients retorna 422 para menor sem responsável', function (): void {
    Passport::actingAs($this->admin);

    $this->postJson('/api/v1/clients', [
        'full_name' => 'Menor',
        'cpf' => CPF_A,
        'birth_date' => now()->subYears(10)->toDateString(),
        'phone' => '48999990000',
        'gender' => 'other',
    ])
        ->assertStatus(422)
        ->assertJsonPath('code', 'VALIDATION_ERROR')
        ->assertJsonStructure(['details' => ['guardian_name', 'guardian_cpf']]);
});

it('POST /api/v1/clients cria menor com responsável', function (): void {
    Passport::actingAs($this->admin);

    $this->postJson('/api/v1/clients', [
        'full_name' => 'Menor Com Responsável',
        'cpf' => CPF_A,
        'birth_date' => now()->subYears(10)->toDateString(),
        'phone' => '48999990000',
        'gender' => 'other',
        'guardian_name' => 'Responsável',
        'guardian_cpf' => CPF_B,
    ])->assertCreated();
});

// ─── PUT /api/v1/clients/{id} ────────────────────────────────────────────────

it('PUT /api/v1/clients/{id} atualiza dados cadastrais', function (): void {
    $client = makeClient($this->clinic->id, ['cpf' => '52998224725']);

    Passport::actingAs($this->admin);

    $this->putJson("/api/v1/clients/{$client->id}", [
        'full_name' => 'Nome Atualizado',
        'cpf' => CPF_A,
        'birth_date' => '1990-05-20',
        'phone' => '48911112222',
        'gender' => 'female',
    ])
        ->assertOk()
        ->assertJsonPath('data.full_name', 'Nome Atualizado')
        ->assertJsonPath('data.phone', '48911112222');
});

// ─── DELETE /api/v1/clients/{id} ─────────────────────────────────────────────

it('DELETE /api/v1/clients/{id} inativa cliente sem excluir', function (): void {
    $client = makeClient($this->clinic->id, ['cpf' => '52998224725']);

    Passport::actingAs($this->admin);

    $this->deleteJson("/api/v1/clients/{$client->id}")->assertNoContent();

    $fresh = User::find($client->id);
    expect($fresh)->not->toBeNull()
        ->and($fresh->is_active)->toBeFalse();
});

// ─── GET /api/v1/clients/{id}/appointments ───────────────────────────────────

it('GET /api/v1/clients/{id}/appointments sem filtro devolve todos os status', function (): void {
    $client = makeClient($this->clinic->id, ['cpf' => '52998224725']);
    $procedure = Procedure::factory()->create(['clinic_id' => $this->clinic->id]);

    $base = [
        'clinic_id' => $this->clinic->id,
        'client_id' => $client->id,
        'professional_id' => $this->professional->id,
        'procedure_id' => $procedure->id,
    ];

    foreach ([AppointmentStatus::Completed, AppointmentStatus::Cancelled, AppointmentStatus::Pending] as $status) {
        Appointment::factory()->create([...$base, 'status' => $status]);
    }

    Passport::actingAs($this->admin);

    $response = $this->getJson("/api/v1/clients/{$client->id}/appointments")
        ->assertOk()
        ->assertJsonStructure(['data' => [['id', 'status', 'starts_at', 'procedure']], 'meta'])
        ->assertJsonCount(3, 'data');

    expect(collect($response->json('data'))->pluck('status')->sort()->values()->all())
        ->toBe(['cancelled', 'completed', 'pending']);
});

it('GET /api/v1/clients/{id}/appointments mantém no histórico o nome do profissional desligado', function (): void {
    $client = makeClient($this->clinic->id);
    attendClient($this->clinic->id, $this->professional->id, $client->id);
    $this->professional->delete();

    Passport::actingAs($this->admin);

    $this->getJson("/api/v1/clients/{$client->id}/appointments")
        ->assertOk()
        ->assertJsonPath('data.0.professional', ['id' => $this->professional->id, 'name' => $this->professional->name]);
});

it('GET /api/v1/clients/{id}/appointments responde 404 para o cliente excluído', function (): void {
    $client = makeClient($this->clinic->id);
    attendClient($this->clinic->id, $this->professional->id, $client->id);
    $client->delete();

    Passport::actingAs($this->admin);

    $this->getJson("/api/v1/clients/{$client->id}/appointments")
        ->assertNotFound()
        ->assertJsonPath('code', 'NOT_FOUND');
});

it('GET /api/v1/clients/{id}/appointments filtra por status', function (): void {
    $client = makeClient($this->clinic->id, ['cpf' => '52998224725']);
    $procedure = Procedure::factory()->create(['clinic_id' => $this->clinic->id]);

    $base = [
        'clinic_id' => $this->clinic->id,
        'client_id' => $client->id,
        'professional_id' => $this->professional->id,
        'procedure_id' => $procedure->id,
    ];

    Appointment::factory()->count(3)->create([...$base, 'status' => AppointmentStatus::Completed]);
    Appointment::factory()->count(2)->create([...$base, 'status' => AppointmentStatus::Pending]);

    Passport::actingAs($this->admin);

    $this->getJson("/api/v1/clients/{$client->id}/appointments?status=completed")
        ->assertOk()
        ->assertJsonCount(3, 'data')
        ->assertJsonPath('data.0.status', 'completed');
});

it('GET /api/v1/clients/{id}/appointments rejeita status inválido', function (): void {
    $client = makeClient($this->clinic->id, ['cpf' => '52998224725']);

    Passport::actingAs($this->admin);

    $this->getJson("/api/v1/clients/{$client->id}/appointments?status=foo")
        ->assertStatus(422)
        ->assertJsonPath('code', 'VALIDATION_ERROR');
});

// ─── Mascaramento de dados sensíveis ─────────────────────────────────────────

it('mascara CPF e oculta data de nascimento para profissional', function (): void {
    $client = makeClient($this->clinic->id, ['cpf' => '52998224725', 'birth_date' => '1990-05-20']);

    app(PermissionRegistrar::class)->setPermissionsTeamId($this->clinic->id);
    $this->professional->givePermissionTo('patients.view');

    Passport::actingAs($this->professional);

    $this->getJson("/api/v1/clients/{$client->id}")
        ->assertOk()
        ->assertJsonPath('data.cpf', '***.982.247-**')
        ->assertJsonPath('data.birth_date', null)
        ->assertJsonPath('data.age', fn ($age) => is_int($age));
});

it('retorna CPF completo para recepcionista', function (): void {
    $client = makeClient($this->clinic->id, ['cpf' => '52998224725']);

    Passport::actingAs($this->receptionist);

    $this->getJson("/api/v1/clients/{$client->id}")
        ->assertOk()
        ->assertJsonPath('data.cpf', '529.982.247-25');
});

// ─── Alcance do profissional ao cadastro do paciente ─────────────────────────

it('entrega ao profissional o cadastro do paciente que ele atendeu, com CPF mascarado e sem data de nascimento', function (): void {
    $client = makeClient($this->clinic->id, ['cpf' => '52998224725', 'birth_date' => '1990-05-20']);
    attendClient($this->clinic->id, $this->professional->id, $client->id);

    Passport::actingAs($this->professional);

    $this->getJson("/api/v1/clients/{$client->id}")
        ->assertOk()
        ->assertJsonPath('data.id', $client->id)
        ->assertJsonPath('data.cpf', '***.982.247-**')
        ->assertJsonPath('data.birth_date', null);
});

it('nega ao profissional o paciente da própria clínica que ele não atendeu, com o mesmo 404 de paciente inexistente', function (): void {
    $client = makeClient($this->clinic->id, ['cpf' => '52998224725']);
    $colleague = User::factory()->create(['clinic_id' => $this->clinic->id, 'is_active' => true]);
    attendClient($this->clinic->id, $colleague->id, $client->id);

    Passport::actingAs($this->professional);

    $inexistent = $this->getJson('/api/v1/clients/'.Str::uuid())->assertNotFound()->json();

    $this->getJson("/api/v1/clients/{$client->id}")
        ->assertNotFound()
        ->assertExactJson($inexistent);
});

it('entrega o cadastro do paciente a admin, owner e recepcionista sem que tenham atendido', function (): void {
    $client = makeClient($this->clinic->id, ['cpf' => '52998224725']);

    app(PermissionRegistrar::class)->setPermissionsTeamId($this->clinic->id);
    $owner = User::factory()->create(['clinic_id' => $this->clinic->id, 'is_active' => true]);
    $owner->assignRole('owner');

    foreach ([$this->admin, $owner, $this->receptionist] as $actor) {
        Passport::actingAs($actor);

        $this->getJson("/api/v1/clients/{$client->id}")
            ->assertOk()
            ->assertJsonPath('data.id', $client->id);
    }
});

it('nega o cadastro de cliente de outra clínica a todos os papéis, inclusive ao profissional que o atendeu lá', function (): void {
    $otherClinic = Clinic::factory()->create();
    $client = makeClient($otherClinic->id, ['cpf' => '52998224725']);
    attendClient($otherClinic->id, $this->professional->id, $client->id);

    foreach ([$this->admin, $this->receptionist, $this->professional] as $actor) {
        Passport::actingAs($actor);

        $this->getJson("/api/v1/clients/{$client->id}")
            ->assertNotFound()
            ->assertJsonPath('code', 'NOT_FOUND');
    }
});

// ─── Gênero no contrato ──────────────────────────────────────────────────────

it('devolve o gênero como a string do contrato na criação, na edição, no detalhe e na listagem', function (): void {
    Passport::actingAs($this->admin);

    $payload = [
        'full_name' => 'Maria Souza',
        'cpf' => CPF_A,
        'birth_date' => '1990-05-20',
        'phone' => '48999990000',
        'gender' => 'female',
    ];

    $id = $this->postJson('/api/v1/clients', $payload)
        ->assertCreated()
        ->assertJsonPath('data.gender', 'female')
        ->json('data.id');

    $this->putJson("/api/v1/clients/{$id}", [...$payload, 'gender' => 'other'])
        ->assertOk()
        ->assertJsonPath('data.gender', 'other');

    $this->getJson("/api/v1/clients/{$id}")->assertOk()->assertJsonPath('data.gender', 'other');

    $this->getJson('/api/v1/clients')->assertOk()->assertJsonPath('data.0.gender', 'other');
});

it('recusa gênero fora do conjunto com a mensagem traduzida na chave gender', function (): void {
    Passport::actingAs($this->admin);

    $this->postJson('/api/v1/clients', [
        'full_name' => 'Maria Souza',
        'cpf' => CPF_A,
        'birth_date' => '1990-05-20',
        'phone' => '48999990000',
        'gender' => 'Feminino',
    ])
        ->assertUnprocessable()
        ->assertJsonPath('code', 'VALIDATION_ERROR')
        ->assertJsonPath('details.gender', ['O valor do campo gender é inválido.']);
});

describe('papel da matriz com medical-records.full-access e sem patients.view', function (): void {
    beforeEach(function (): void {
        Role::query()->where('clinic_id', $this->clinic->id)->where('name', 'admin')->sole()
            ->syncPermissions(['medical-records.view', 'medical-records.full-access', 'medical-records.create']);

        $this->fullAccess = $this->admin->fresh();
    });

    it('GET /api/v1/clients lista a clínica inteira, uma vez cada, inclusive quem ele não atendeu, sem pacientes de outra clínica', function (): void {
        $attended = makeClient($this->clinic->id, ['name' => 'Ana Atendida', 'cpf' => '52998224725']);
        attendClient($this->clinic->id, $this->fullAccess->id, $attended->id);
        attendClient($this->clinic->id, $this->fullAccess->id, $attended->id);
        $neverAttended = makeClient($this->clinic->id, ['name' => 'Bia Sem Atendimento', 'cpf' => '11144477735']);
        makeClient(Clinic::factory()->create()->id, ['name' => 'Aaa Outra Clínica', 'cpf' => '39053344705']);

        Passport::actingAs($this->fullAccess);

        expect(array_column($this->getJson('/api/v1/clients')->assertOk()->json('data'), 'id'))
            ->toBe([$attended->id, $neverAttended->id]);
    });

    it('lê a ficha de paciente que não atendeu', function (): void {
        $client = makeClient($this->clinic->id);

        Passport::actingAs($this->fullAccess);

        $this->getJson("/api/v1/clients/{$client->id}")->assertOk();
    });
});

it('nega com 403 a lista e a ficha a quem tem só medical-records.full-access, sem patients.view nem medical-records.view', function (): void {
    $client = makeClient($this->clinic->id);

    Role::query()->where('clinic_id', $this->clinic->id)->where('name', 'admin')->sole()
        ->syncPermissions(['medical-records.full-access']);

    Passport::actingAs($this->admin->fresh());

    $this->getJson('/api/v1/clients')->assertForbidden()->assertJsonPath('code', 'FORBIDDEN');
    $this->getJson("/api/v1/clients/{$client->id}")->assertForbidden()->assertJsonPath('code', 'FORBIDDEN');
});

describe('papel com patients.view e medical-records.view, sem medical-records.full-access', function (): void {
    beforeEach(function (): void {
        $this->app->instance(PdfRendererInterface::class, new FakePdfRenderer);

        Role::query()->where('clinic_id', $this->clinic->id)->where('name', 'receptionist')->sole()
            ->givePermissionTo('medical-records.view');

        $this->clinicalReader = $this->receptionist->fresh();
    });

    it('responde 404 ao conteúdo clínico do paciente que ele não atendeu e entrega o do paciente atendido', function (string $resource): void {
        $attended = makeClient($this->clinic->id, ['cpf' => '52998224725']);
        attendClient($this->clinic->id, $this->clinicalReader->id, $attended->id);
        $notAttended = makeClient($this->clinic->id, ['cpf' => '11144477735']);
        attendClient($this->clinic->id, $this->professional->id, $notAttended->id);

        Passport::actingAs($this->clinicalReader);

        $this->getJson("/api/v1/clients/{$notAttended->id}/{$resource}")
            ->assertNotFound()
            ->assertJsonPath('code', 'NOT_FOUND');

        $this->getJson("/api/v1/clients/{$attended->id}/{$resource}")->assertOk();
    })->with([
        'PDF do prontuário' => ['medical-record.pdf'],
        'anotações clínicas' => ['notes'],
        'documentos' => ['documents'],
    ]);
});
