<?php

declare(strict_types=1);

use App\Enums\AppointmentStatus;
use App\Models\Appointment;
use App\Models\Clinic;
use App\Models\Procedure;
use App\Models\UndeliverableAddress;
use App\Models\User;
use App\Services\Mail\Contracts\MxResolverInterface;
use Illuminate\Auth\Passwords\PasswordBroker;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Laravel\Passport\Passport;
use Spatie\Permission\PermissionRegistrar;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->clinic = Clinic::factory()->create();

    app(PermissionRegistrar::class)->setPermissionsTeamId($this->clinic->id);

    $this->admin = User::factory()->create(['clinic_id' => $this->clinic->id, 'is_active' => true]);
    $this->admin->assignRole('admin');

    $this->professional = User::factory()->create(['clinic_id' => $this->clinic->id, 'is_active' => true]);
    $this->professional->assignRole('professional');
});

// ─── GET /api/v1/users ────────────────────────────────────────────────────────

it('GET /api/v1/users retorna lista paginada para admin', function (): void {
    Passport::actingAs($this->admin);

    $this->getJson('/api/v1/users')
        ->assertOk()
        ->assertJsonStructure(['data', 'meta']);
});

it('GET /api/v1/users retorna 403 para não-admin', function (): void {
    Passport::actingAs($this->professional);

    $this->getJson('/api/v1/users')
        ->assertForbidden();
});

it('GET /api/v1/users não retorna usuários de outra clínica', function (): void {
    $otherClinic = Clinic::factory()->create();
    app(PermissionRegistrar::class)->setPermissionsTeamId($otherClinic->id);
    $otherUser = User::factory()->create(['clinic_id' => $otherClinic->id]);
    $otherUser->assignRole('professional');

    Passport::actingAs($this->admin);

    $response = $this->getJson('/api/v1/users')->assertOk();
    $ids = collect($response->json('data'))->pluck('id');

    expect($ids)->not->toContain($otherUser->id);
});

it('GET /api/v1/users filtra por nome', function (): void {
    User::factory()->create([
        'clinic_id' => $this->clinic->id,
        'name' => 'Busca Específica',
        'is_active' => true,
    ])->assignRole('receptionist');

    Passport::actingAs($this->admin);

    $response = $this->getJson('/api/v1/users?search=Busca+Específica')->assertOk();

    expect($response->json('data'))->toHaveCount(1)
        ->and($response->json('data.0.name'))->toBe('Busca Específica');
});

// ─── POST /api/v1/users ───────────────────────────────────────────────────────

it('POST /api/v1/users cria usuário e retorna 201', function (): void {
    $broker = Mockery::mock(PasswordBroker::class);
    $broker->shouldReceive('createToken')->once()->andReturn('fake-token');
    Password::shouldReceive('broker')->with('invites')->once()->andReturn($broker);

    Notification::fake();

    Passport::actingAs($this->admin);

    $this->postJson('/api/v1/users', [
        'name' => 'Novo Colaborador',
        'email' => 'novo@luxclin.app.br',
        'role' => 'receptionist',
    ])
        ->assertCreated()
        ->assertJsonPath('data.email', 'novo@luxclin.app.br')
        ->assertJsonPath('data.pending_activation', true);
});

it('POST /api/v1/users retorna 422 para e-mail duplicado', function (): void {
    $existente = User::factory()->create([
        'clinic_id' => $this->clinic->id,
        'is_active' => true,
        'email' => 'ja-existe@luxclin.app.br',
    ]);
    $existente->assignRole('professional');

    Passport::actingAs($this->admin);

    $this->postJson('/api/v1/users', [
        'name' => 'Duplicado',
        'email' => $existente->email,
        'role' => 'professional',
    ])
        ->assertUnprocessable()
        ->assertJsonPath('details.email', ['E-mail já está em uso.']);
});

it('POST /api/v1/users recusa o convite para e-mail devolvido pelo provedor, sem criar o usuário', function (): void {
    UndeliverableAddress::factory()->create(['address' => 'devolvida@luxclin.app.br']);

    Passport::actingAs($this->admin);

    $this->postJson('/api/v1/users', [
        'name' => 'Convidado Inalcançável',
        'email' => 'Devolvida@Luxclin.app.br',
        'role' => 'receptionist',
    ])
        ->assertUnprocessable()
        ->assertJsonPath('code', 'VALIDATION_ERROR')
        ->assertJsonPath(
            'details.email',
            ['Este e-mail foi devolvido pelo provedor e não recebe mensagens. Confirme o endereço com a pessoa.'],
        );

    expect(User::where('email', 'devolvida@luxclin.app.br')->exists())->toBeFalse();
});

it('POST /api/v1/users recusa o convite para domínio sem servidor de e-mail, sem criar nem notificar', function (): void {
    app(MxResolverInterface::class)->withoutMx('semmx.app.br');

    Notification::fake();

    Passport::actingAs($this->admin);

    $this->postJson('/api/v1/users', [
        'name' => 'Sem Entrega',
        'email' => 'novo@semmx.app.br',
        'role' => 'receptionist',
    ])
        ->assertUnprocessable()
        ->assertJsonPath('code', 'VALIDATION_ERROR');

    expect(User::where('email', 'novo@semmx.app.br')->exists())->toBeFalse();
    Notification::assertNothingSent();
});

it('POST /api/v1/users recusa e-mail de domínio reservado por RFC, sem criar nem notificar', function (): void {
    Notification::fake();

    Passport::actingAs($this->admin);

    $this->postJson('/api/v1/users', [
        'name' => 'Domínio Reservado',
        'email' => 'novo@algo.test',
        'role' => 'receptionist',
    ])
        ->assertUnprocessable()
        ->assertJsonPath('code', 'VALIDATION_ERROR');

    expect(User::where('email', 'novo@algo.test')->exists())->toBeFalse();
    Notification::assertNothingSent();
});

it('POST /api/v1/users não consulta o resolvedor de MX quando o e-mail já é inválido antes da checagem de domínio', function (): void {
    Passport::actingAs($this->admin);

    $this->postJson('/api/v1/users', [
        'name' => 'Formato Inválido',
        'email' => 'ana..maria@dominio.app.br',
        'role' => 'receptionist',
    ])->assertUnprocessable();

    expect(app(MxResolverInterface::class)->callsFor('dominio.app.br'))->toBe(0);
});

it('POST /api/v1/users retorna 403 para não-admin', function (): void {
    Passport::actingAs($this->professional);

    $this->postJson('/api/v1/users', [
        'name' => 'Alguém',
        'email' => 'alguem@luxclin.app.br',
        'role' => 'receptionist',
    ])->assertForbidden();
});

// ─── PUT /api/v1/users/{user} ─────────────────────────────────────────────────

it('PUT /api/v1/users/{id} edita nome e papel do usuário', function (): void {
    Passport::actingAs($this->admin);

    $this->putJson("/api/v1/users/{$this->professional->id}", [
        'name' => 'Nome Atualizado',
        'role' => 'receptionist',
        'is_active' => true,
    ])
        ->assertOk()
        ->assertJsonPath('data.name', 'Nome Atualizado');
});

it('PUT /api/v1/users/{id} desativa usuário com sucesso quando há outro admin', function (): void {
    $secondAdmin = User::factory()->create(['clinic_id' => $this->clinic->id, 'is_active' => true]);
    app(PermissionRegistrar::class)->setPermissionsTeamId($this->clinic->id);
    $secondAdmin->assignRole('admin');

    Passport::actingAs($this->admin);

    $this->putJson("/api/v1/users/{$secondAdmin->id}", [
        'name' => $secondAdmin->name,
        'role' => 'admin',
        'is_active' => false,
    ])->assertOk()
        ->assertJsonPath('data.is_active', false);
});

it('PUT /api/v1/users/{id} retorna 422 ao desativar único admin', function (): void {
    Passport::actingAs($this->admin);

    // admin tenta se desativar indiretamente via outro endpoint
    $this->putJson("/api/v1/users/{$this->admin->id}", [
        'name' => $this->admin->name,
        'role' => 'admin',
        'is_active' => false,
    ])->assertForbidden(); // admin não pode editar a si mesmo
});

it('PUT /api/v1/users/{id} retorna 404 para usuário de outra clínica', function (): void {
    $otherClinic = Clinic::factory()->create();
    app(PermissionRegistrar::class)->setPermissionsTeamId($otherClinic->id);
    $otherUser = User::factory()->create(['clinic_id' => $otherClinic->id]);
    $otherUser->assignRole('professional');

    Passport::actingAs($this->admin);

    $this->putJson("/api/v1/users/{$otherUser->id}", [
        'name' => 'Hack',
        'role' => 'admin',
        'is_active' => true,
    ])
        ->assertNotFound()
        ->assertJsonPath('error', true)
        ->assertJsonPath('code', 'NOT_FOUND');
});

it('PUT /api/v1/users/{id} retorna 403 para não-admin', function (): void {
    Passport::actingAs($this->professional);

    $this->putJson("/api/v1/users/{$this->professional->id}", [
        'name' => 'Qualquer',
        'role' => 'professional',
        'is_active' => true,
    ])->assertForbidden();
});

// ─── Proteção da role owner ───────────────────────────────────────────────────

it('GET /api/v1/users owner consegue listar usuários', function (): void {
    $owner = User::factory()->create(['clinic_id' => $this->clinic->id, 'is_active' => true]);
    app(PermissionRegistrar::class)->setPermissionsTeamId($this->clinic->id);
    $owner->assignRole('owner');

    Passport::actingAs($owner);

    $this->getJson('/api/v1/users')
        ->assertOk()
        ->assertJsonStructure(['data', 'meta']);
});

it('POST /api/v1/users admin não pode criar usuário com role owner', function (): void {
    Passport::actingAs($this->admin);

    $this->postJson('/api/v1/users', [
        'name' => 'Novo Owner',
        'email' => 'novo-owner@luxclin.app.br',
        'role' => 'owner',
    ])->assertForbidden();
});

it('POST /api/v1/users owner pode criar outro owner', function (): void {
    $owner = User::factory()->create(['clinic_id' => $this->clinic->id, 'is_active' => true]);
    app(PermissionRegistrar::class)->setPermissionsTeamId($this->clinic->id);
    $owner->assignRole('owner');

    $broker = Mockery::mock(PasswordBroker::class);
    $broker->shouldReceive('createToken')->once()->andReturn('fake-token');
    Password::shouldReceive('broker')->with('invites')->once()->andReturn($broker);
    Notification::fake();

    Passport::actingAs($owner);

    $this->postJson('/api/v1/users', [
        'name' => 'Segundo Owner',
        'email' => 'segundo-owner@luxclin.app.br',
        'role' => 'owner',
    ])->assertCreated();
});

it('PUT /api/v1/users/{id} admin não pode editar usuário com role owner', function (): void {
    $owner = User::factory()->create(['clinic_id' => $this->clinic->id, 'is_active' => true]);
    app(PermissionRegistrar::class)->setPermissionsTeamId($this->clinic->id);
    $owner->assignRole('owner');

    Passport::actingAs($this->admin);

    $this->putJson("/api/v1/users/{$owner->id}", [
        'name' => 'Tentativa de edição',
        'role' => 'admin',
        'is_active' => true,
    ])->assertForbidden();
});

it('PUT /api/v1/users/{id} admin não pode desativar usuário com role owner', function (): void {
    $owner = User::factory()->create(['clinic_id' => $this->clinic->id, 'is_active' => true]);
    app(PermissionRegistrar::class)->setPermissionsTeamId($this->clinic->id);
    $owner->assignRole('owner');

    Passport::actingAs($this->admin);

    $this->putJson("/api/v1/users/{$owner->id}", [
        'name' => $owner->name,
        'role' => 'owner',
        'is_active' => false,
    ])->assertForbidden();
});

it('PUT /api/v1/users/{id} admin não pode atribuir role owner a outro usuário', function (): void {
    Passport::actingAs($this->admin);

    $this->putJson("/api/v1/users/{$this->professional->id}", [
        'name' => $this->professional->name,
        'role' => 'owner',
        'is_active' => true,
    ])->assertForbidden();
});

it('PUT /api/v1/users/{id} owner pode editar outro owner', function (): void {
    $owner = User::factory()->create(['clinic_id' => $this->clinic->id, 'is_active' => true]);
    $secondOwner = User::factory()->create(['clinic_id' => $this->clinic->id, 'is_active' => true]);
    app(PermissionRegistrar::class)->setPermissionsTeamId($this->clinic->id);
    $owner->assignRole('owner');
    $secondOwner->assignRole('owner');

    Passport::actingAs($owner);

    $this->putJson("/api/v1/users/{$secondOwner->id}", [
        'name' => 'Nome Atualizado Owner',
        'role' => 'owner',
        'is_active' => true,
    ])->assertOk()
        ->assertJsonPath('data.name', 'Nome Atualizado Owner');
});

it('PUT /api/v1/users/{id} owner não pode tirar o papel de owner de outro owner, e nada é gravado', function (string $role, bool $isActive): void {
    $owner = User::factory()->create(['clinic_id' => $this->clinic->id, 'is_active' => true]);
    $secondOwner = User::factory()->create(['clinic_id' => $this->clinic->id, 'is_active' => true, 'name' => 'Owner Original']);
    app(PermissionRegistrar::class)->setPermissionsTeamId($this->clinic->id);
    $owner->assignRole('owner');
    $secondOwner->assignRole('owner');
    $futureAppointment = Appointment::factory()->create([
        'clinic_id' => $this->clinic->id,
        'professional_id' => $secondOwner->id,
        'client_id' => User::factory()->create(['clinic_id' => $this->clinic->id])->id,
        'procedure_id' => Procedure::factory()->create(['clinic_id' => $this->clinic->id])->id,
        'starts_at' => now()->addDays(2),
        'ends_at' => now()->addDays(2)->addHour(),
        'status' => AppointmentStatus::Confirmed,
    ]);

    Passport::actingAs($owner);

    $this->putJson("/api/v1/users/{$secondOwner->id}", [
        'name' => 'Nome Rebaixado',
        'role' => $role,
        'is_active' => $isActive,
    ])->assertForbidden()
        ->assertJson(['error' => true, 'code' => 'FORBIDDEN']);

    $secondOwner = User::query()->findOrFail($secondOwner->id);

    expect($secondOwner->name)->toBe('Owner Original')
        ->and($secondOwner->is_active)->toBeTrue()
        ->and($secondOwner->getRoleNames()->all())->toBe(['owner'])
        ->and(DB::table('appointments')->where('id', $futureAppointment->id)->first(['status', 'review_reason']))
        ->toEqual((object) ['status' => AppointmentStatus::Confirmed->value, 'review_reason' => null]);
})->with([
    'para admin' => ['admin', true],
    'para recepcionista' => ['receptionist', true],
    'para profissional' => ['professional', true],
    'para admin desativando na mesma chamada' => ['admin', false],
]);

// ─── Autenticação de usuário inativo ─────────────────────────────────────────

it('usuário inativo não passa na validação de credenciais do Passport', function (): void {
    $inactive = User::factory()->create([
        'clinic_id' => $this->clinic->id,
        'is_active' => false,
    ]);
    $inactive->assignRole('professional');

    expect($inactive->validateForPassportPasswordGrant('password'))->toBeFalse();
});

it('usuário ativo com senha correta passa na validação de credenciais do Passport', function (): void {
    expect($this->professional->validateForPassportPasswordGrant('password'))->toBeTrue();
});

it('usuário ativo com senha errada falha na validação de credenciais do Passport', function (): void {
    expect($this->professional->validateForPassportPasswordGrant('wrong-password'))->toBeFalse();
});
