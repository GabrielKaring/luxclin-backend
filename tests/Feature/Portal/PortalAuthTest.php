<?php

declare(strict_types=1);

use App\Models\Clinic;
use App\Models\User;
use App\Services\Mail\Contracts\MxResolverInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\PermissionRegistrar;
use Tests\Support\PassportProxyClient;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->clinic = Clinic::factory()->create();

    app(PermissionRegistrar::class)->setPermissionsTeamId($this->clinic->id);

    PassportProxyClient::configure();
});

// ─── POST /api/v1/portal/register ────────────────────────────────────────────

it('POST /api/v1/portal/register cria novo cliente e retorna tokens', function (): void {
    $this->postJson('/api/v1/portal/register', [
        'name' => 'Maria Paciente',
        'email' => 'maria@email.com',
        'password' => 'Senha@2026',
        'password_confirmation' => 'Senha@2026',
        'cpf' => '529.982.247-25',
        'phone' => '(48) 99999-0001',
        'clinic_id' => $this->clinic->id,
    ])
        ->assertCreated()
        ->assertJsonStructure(['data' => ['access_token', 'refresh_token', 'user']]);

    $this->assertDatabaseHas('users', [
        'email' => 'maria@email.com',
        'cpf' => '52998224725',
        'clinic_id' => $this->clinic->id,
    ]);
});

it('POST /api/v1/portal/register recusa e-mail cujo domínio não publica servidor de e-mail, sem criar o cliente', function (): void {
    app(MxResolverInterface::class)->withoutMx('semmx.app.br');

    $this->postJson('/api/v1/portal/register', [
        'name' => 'Sem Entrega',
        'email' => 'paciente@semmx.app.br',
        'password' => 'Senha@2026',
        'password_confirmation' => 'Senha@2026',
        'cpf' => '987.654.321-00',
        'phone' => '(48) 99999-0009',
        'clinic_id' => $this->clinic->id,
    ])
        ->assertUnprocessable()
        ->assertJsonPath('code', 'VALIDATION_ERROR');

    expect(User::where('email', 'paciente@semmx.app.br')->exists())->toBeFalse();
});

it('POST /api/v1/portal/register recusa domínio reservado por RFC antes de qualquer consulta de MX, sem criar o cliente', function (): void {
    $this->postJson('/api/v1/portal/register', [
        'name' => 'Domínio Reservado',
        'email' => 'paciente@algo.test',
        'password' => 'Senha@2026',
        'password_confirmation' => 'Senha@2026',
        'cpf' => '111.444.777-35',
        'phone' => '(48) 99999-0010',
        'clinic_id' => $this->clinic->id,
    ])
        ->assertUnprocessable()
        ->assertJsonPath('code', 'VALIDATION_ERROR');

    expect(User::where('email', 'paciente@algo.test')->exists())->toBeFalse();
});

it('POST /api/v1/portal/register atribui role client ao novo usuário', function (): void {
    $this->postJson('/api/v1/portal/register', [
        'name' => 'Carlos Paciente',
        'email' => 'carlos@email.com',
        'password' => 'Senha@2026',
        'password_confirmation' => 'Senha@2026',
        'cpf' => '111.444.777-35',
        'phone' => '(48) 99999-0002',
        'clinic_id' => $this->clinic->id,
    ])->assertCreated();

    $user = User::where('email', 'carlos@email.com')->first();

    expect($user->hasRole('client'))->toBeTrue();
});

it('POST /api/v1/portal/register reivindica ficha sem e-mail e sem senha, preservando nome e telefone', function (): void {
    $existing = User::factory()->create([
        'name' => 'Existente',
        'cpf' => '98765432100',
        'clinic_id' => $this->clinic->id,
        'email' => null,
        'password' => null,
        'phone' => '(48) 97777-0000',
        'is_active' => true,
    ]);

    $this->postJson('/api/v1/portal/register', [
        'name' => 'Nome Informado No Cadastro',
        'email' => 'novo@email.com',
        'password' => 'Senha@2026',
        'password_confirmation' => 'Senha@2026',
        'cpf' => '987.654.321-00',
        'clinic_id' => $this->clinic->id,
    ])
        ->assertCreated()
        ->assertJsonStructure(['data' => ['access_token', 'refresh_token', 'user']])
        ->assertJsonPath('data.user.name', 'Existente');

    $this->assertDatabaseHas('users', [
        'id' => $existing->id,
        'email' => 'novo@email.com',
        'phone' => '(48) 97777-0000',
    ]);
});

it('POST /api/v1/portal/register encontra a ficha gravada em dígitos mesmo com CPF mascarado no payload', function (): void {
    $existing = User::factory()->create([
        'name' => 'Existente',
        'cpf' => '52998224725',
        'clinic_id' => $this->clinic->id,
        'email' => null,
        'password' => null,
        'is_active' => true,
    ]);

    $this->postJson('/api/v1/portal/register', [
        'name' => 'Existente',
        'email' => 'novo@email.com',
        'password' => 'Senha@2026',
        'password_confirmation' => 'Senha@2026',
        'cpf' => '529.982.247-25',
        'clinic_id' => $this->clinic->id,
    ])->assertCreated();

    expect(User::where('cpf', '52998224725')->count())->toBe(1);
    $this->assertDatabaseHas('users', [
        'id' => $existing->id,
        'email' => 'novo@email.com',
    ]);
});

describe('recusa da reivindicação de ficha do portal', function (): void {
    it('recusa com 422 e mesma mensagem, para não virar oráculo de enumeração', function (string $overrides, mixed $value): void {
        $existing = User::factory()->create(array_merge([
            'name' => 'Existente',
            'cpf' => '98765432100',
            'clinic_id' => $this->clinic->id,
            'email' => null,
            'password' => null,
            'is_active' => true,
        ], [$overrides => $value]));

        $response = $this->postJson('/api/v1/portal/register', [
            'name' => 'Invasor',
            'email' => 'invasor@email.com',
            'password' => 'Senha@2026',
            'password_confirmation' => 'Senha@2026',
            'cpf' => '987.654.321-00',
            'clinic_id' => $this->clinic->id,
        ]);

        $response->assertUnprocessable()
            ->assertJsonPath('code', 'VALIDATION_ERROR')
            ->assertJsonPath('details.cpf.0', 'Não foi possível concluir o cadastro com estes dados. Se você já tem acesso ao portal, entre com sua senha ou use a recuperação de senha.');

        $this->assertDatabaseHas('users', [
            'id' => $existing->id,
            'email' => $existing->email,
        ]);
        $this->assertDatabaseMissing('users', ['email' => 'invasor@email.com']);
    })->with([
        'ficha já tem senha' => ['password', 'senha-existente'],
        'ficha já tem e-mail' => ['email', 'dono@email.com'],
        'ficha está inativa' => ['is_active', false],
    ]);
});

it('POST /api/v1/portal/register retorna 422 para clinic_id inexistente', function (): void {
    $this->postJson('/api/v1/portal/register', [
        'name' => 'Paciente',
        'email' => 'paciente@email.com',
        'password' => 'Senha@2026',
        'password_confirmation' => 'Senha@2026',
        'cpf' => '000.000.000-00',
        'clinic_id' => '00000000-0000-0000-0000-000000000000',
    ])->assertUnprocessable()
        ->assertJsonValidationErrors('clinic_id', 'details');
});

it('POST /api/v1/portal/register retorna 422 para clinic_id de clínica removida', function (): void {
    $deletedClinic = Clinic::factory()->create();
    $deletedClinic->delete();

    $this->postJson('/api/v1/portal/register', [
        'name' => 'Paciente Órfão',
        'email' => 'orfao@email.com',
        'password' => 'Senha@2026',
        'password_confirmation' => 'Senha@2026',
        'cpf' => '321.654.987-00',
        'clinic_id' => $deletedClinic->id,
    ])->assertUnprocessable()
        ->assertJsonValidationErrors('clinic_id', 'details');

    $this->assertDatabaseMissing('users', ['email' => 'orfao@email.com']);
});

it('POST /api/v1/portal/register retorna 422 para clinic_id malformado', function (): void {
    $this->postJson('/api/v1/portal/register', [
        'name' => 'Paciente',
        'email' => 'malformado@email.com',
        'password' => 'Senha@2026',
        'password_confirmation' => 'Senha@2026',
        'cpf' => '741.852.963-00',
        'clinic_id' => 'nao-e-um-uuid',
    ])->assertUnprocessable()
        ->assertJsonValidationErrors('clinic_id', 'details');
});

it('POST /api/v1/portal/register retorna 422 para e-mail duplicado', function (): void {
    User::factory()->create(['email' => 'duplicado@email.com']);

    $this->postJson('/api/v1/portal/register', [
        'name' => 'Outro',
        'email' => 'duplicado@email.com',
        'password' => 'Senha@2026',
        'password_confirmation' => 'Senha@2026',
        'cpf' => '555.444.333-22',
        'phone' => '(48) 99999-0003',
        'clinic_id' => $this->clinic->id,
    ])->assertUnprocessable()
        ->assertJsonValidationErrors('email', 'details');
});

it('recusa com 422 o registro com o CPF de uma ficha removida (soft-deleted) na mesma clínica, sem criar usuário nem ressuscitar a ficha', function (): void {
    $deleted = User::factory()->create([
        'cpf' => '98765432100',
        'clinic_id' => $this->clinic->id,
        'email' => null,
        'password' => null,
        'is_active' => true,
    ]);
    $deleted->delete();

    $usersBefore = User::withTrashed()->count();

    $this->postJson('/api/v1/portal/register', [
        'name' => 'Novo Paciente',
        'email' => 'novo.softdeleted@email.com',
        'password' => 'Senha@2026',
        'password_confirmation' => 'Senha@2026',
        'cpf' => '987.654.321-00',
        'clinic_id' => $this->clinic->id,
    ])
        ->assertUnprocessable()
        ->assertJsonPath('code', 'VALIDATION_ERROR')
        ->assertJsonPath('details.cpf.0', 'Não foi possível concluir o cadastro com estes dados. Se você já tem acesso ao portal, entre com sua senha ou use a recuperação de senha.');

    expect(User::withTrashed()->count())->toBe($usersBefore);

    $deleted->refresh();

    expect($deleted->trashed())->toBeTrue()
        ->and($deleted->email)->toBeNull()
        ->and($deleted->password)->toBeNull();
});

it('não reivindica nem vaza a ficha de outra clínica que compartilha o mesmo CPF, criando uma ficha nova na clínica do registro', function (): void {
    $otherClinic = Clinic::factory()->create();
    $existingOther = User::factory()->create([
        'name' => 'Dono Da Outra Clínica',
        'cpf' => '98765432100',
        'clinic_id' => $otherClinic->id,
        'email' => null,
        'password' => null,
        'is_active' => true,
    ]);

    $this->postJson('/api/v1/portal/register', [
        'name' => 'Paciente Da Clínica Local',
        'email' => 'cross.clinic@email.com',
        'password' => 'Senha@2026',
        'password_confirmation' => 'Senha@2026',
        'cpf' => '987.654.321-00',
        'clinic_id' => $this->clinic->id,
    ])->assertCreated();

    $created = User::where('email', 'cross.clinic@email.com')->sole();

    expect($created->id)->not->toBe($existingOther->id)
        ->and($created->clinic_id)->toBe($this->clinic->id)
        ->and($created->name)->toBe('Paciente Da Clínica Local');

    $this->assertDatabaseHas('users', [
        'id' => $existingOther->id,
        'clinic_id' => $otherClinic->id,
        'name' => 'Dono Da Outra Clínica',
        'email' => null,
    ]);
});

it('POST /api/v1/portal/register retorna 422 para CPF com dígito verificador errado', function (): void {
    $this->postJson('/api/v1/portal/register', [
        'name' => 'Paciente',
        'email' => 'digitoerrado@email.com',
        'password' => 'Senha@2026',
        'password_confirmation' => 'Senha@2026',
        'cpf' => '529.982.247-24',
        'clinic_id' => $this->clinic->id,
    ])->assertUnprocessable()
        ->assertJsonValidationErrors('cpf', 'details');

    $this->assertDatabaseMissing('users', ['email' => 'digitoerrado@email.com']);
});
