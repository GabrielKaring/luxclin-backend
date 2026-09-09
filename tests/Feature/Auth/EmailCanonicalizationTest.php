<?php

declare(strict_types=1);

use App\Enums\InvitationContext;
use App\Models\Clinic;
use App\Models\User;
use App\Notifications\ClinicOnboardingNotification;
use App\Notifications\InviteUserNotification;
use App\Notifications\PasswordResetNotification;
use App\Repositories\Contracts\UserRepositoryInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Laravel\Passport\Passport;
use Spatie\Permission\PermissionRegistrar;
use Tests\Support\PassportProxyClient;

uses(RefreshDatabase::class);

const CANON_MIXED = 'Recepcao@Clinica.com.BR';

const CANON_LOWER = 'recepcao@clinica.com.br';

const CANON_CNPJ = '11222333000181';

const CANON_CNPJ_OUTRO = '79940819000199';

/**
 * Token e e-mail do link de convite, lidos de onde o convidado os leria.
 *
 * @return array{token: string, email: string}
 */
function canonInviteLink(User $invited): array
{
    $urls = [];

    Notification::assertSentTo(
        $invited,
        InviteUserNotification::class,
        function (InviteUserNotification $notification) use (&$urls): bool {
            $urls[] = (string) $notification->toMail()->actionUrl;

            return true;
        },
    );

    parse_str((string) parse_url((string) end($urls), PHP_URL_QUERY), $query);

    return ['token' => (string) ($query['token'] ?? ''), 'email' => (string) ($query['email'] ?? '')];
}

function canonInvite(string $email, string $canonical): User
{
    test()->postJson('/api/v1/users', [
        'name' => 'Convidado',
        'email' => $email,
        'role' => 'receptionist',
    ])->assertCreated();

    return User::query()->where('email', $canonical)->sole();
}

function canonClientPayload(array $extra = []): array
{
    return array_merge([
        'full_name' => 'Maria Souza',
        'cpf' => '529.982.247-25',
        'birth_date' => '1990-05-20',
        'phone' => '(48) 99999-0000',
        'gender' => 'female',
    ], $extra);
}

beforeEach(function (): void {
    Notification::fake();
    PassportProxyClient::configure();

    $this->clinic = Clinic::factory()->create();

    app(PermissionRegistrar::class)->setPermissionsTeamId($this->clinic->id);

    $this->admin = User::factory()->create(['clinic_id' => $this->clinic->id, 'is_active' => true]);
    $this->admin->assignRole('admin');
});

// ─── Convite de caixa mista até a definição da senha ─────────────────────────

it('convida com e-mail de caixa mista gravando e enviando o endereço canônico', function (): void {
    Passport::actingAs($this->admin);

    $this->postJson('/api/v1/users', [
        'name' => 'Convidado da Recepção',
        'email' => CANON_MIXED,
        'role' => 'receptionist',
    ])
        ->assertCreated()
        ->assertJsonPath('data.email', CANON_LOWER);

    $this->assertDatabaseHas('users', ['email' => CANON_LOWER]);
    $this->assertDatabaseMissing('users', ['email' => CANON_MIXED]);

    $invited = User::query()->where('email', CANON_LOWER)->sole();
    $link = canonInviteLink($invited);

    expect($link['email'])->toBe(CANON_LOWER)
        ->and($link['token'])->not->toBeEmpty();

    $this->postJson('/api/v1/auth/set-password', [
        'token' => $link['token'],
        'email' => $link['email'],
        'password' => 'novaSenha@2026',
        'password_confirmation' => 'novaSenha@2026',
    ])->assertOk();

    expect($invited->fresh()->email_verified_at)->not->toBeNull();
});

it('conclui o set-password quando o payload traz a caixa original do convite', function (): void {
    Passport::actingAs($this->admin);

    $invited = canonInvite(CANON_MIXED, CANON_LOWER);
    $link = canonInviteLink($invited);

    $this->postJson('/api/v1/auth/set-password', [
        'token' => $link['token'],
        'email' => CANON_MIXED,
        'password' => 'novaSenha@2026',
        'password_confirmation' => 'novaSenha@2026',
    ])
        ->assertOk()
        ->assertJsonPath('message', 'Senha definida com sucesso.');

    expect($invited->fresh()->email_verified_at)->not->toBeNull();

    $this->postJson('/api/v1/auth/login', [
        'email' => CANON_MIXED,
        'password' => 'novaSenha@2026',
    ])
        ->assertOk()
        ->assertJsonStructure(['data' => ['access_token', 'refresh_token']]);
});

it('não aceita o token de um convite para o e-mail de outro convidado em caixa diferente', function (): void {
    Passport::actingAs($this->admin);

    $primeiro = canonInvite(CANON_MIXED, CANON_LOWER);
    $segundo = canonInvite('Financeiro@Clinica.com.BR', 'financeiro@clinica.com.br');

    $link = canonInviteLink($primeiro);

    $this->postJson('/api/v1/auth/set-password', [
        'token' => $link['token'],
        'email' => 'FINANCEIRO@clinica.com.br',
        'password' => 'novaSenha@2026',
        'password_confirmation' => 'novaSenha@2026',
    ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('token', 'details');

    expect($segundo->fresh()->email_verified_at)->toBeNull()
        ->and($primeiro->fresh()->email_verified_at)->toBeNull();
});

// ─── Login com o e-mail digitado em qualquer caixa ───────────────────────────

it('autentica a conta canônica com o e-mail digitado em qualquer caixa', function (): void {
    User::factory()->create([
        'clinic_id' => $this->clinic->id,
        'email' => CANON_MIXED,
        'password' => 'Password123',
        'is_active' => true,
    ]);

    foreach ([CANON_MIXED, CANON_LOWER, 'RECEPCAO@CLINICA.COM.BR', 'recepCAO@Clinica.Com.br'] as $digitado) {
        $this->postJson('/api/v1/auth/login', [
            'email' => $digitado,
            'password' => 'Password123',
        ])
            ->assertOk()
            ->assertJsonStructure(['data' => ['access_token', 'refresh_token', 'token_type']]);
    }
});

it('não deixa a canonização do e-mail afrouxar a recusa de credencial', function (): void {
    User::factory()->create([
        'clinic_id' => $this->clinic->id,
        'email' => CANON_MIXED,
        'password' => 'Password123',
        'is_active' => true,
    ]);

    User::factory()->create([
        'clinic_id' => $this->clinic->id,
        'email' => 'Inativo@Clinica.com.BR',
        'password' => 'Password123',
        'is_active' => false,
    ]);

    $this->postJson('/api/v1/auth/login', ['email' => CANON_MIXED, 'password' => 'errada'])
        ->assertUnauthorized()
        ->assertJsonPath('code', 'INVALID_CREDENTIALS');

    $this->postJson('/api/v1/auth/login', ['email' => 'INATIVO@clinica.com.br', 'password' => 'Password123'])
        ->assertUnauthorized()
        ->assertJsonPath('code', 'INVALID_CREDENTIALS');

    $this->postJson('/api/v1/auth/login', ['email' => 'Recepcao@Clinica.com', 'password' => 'Password123'])
        ->assertUnauthorized()
        ->assertJsonPath('code', 'INVALID_CREDENTIALS');
});

// ─── Gravação canônica e busca normalizada no repositório ────────────────────

it('grava o e-mail canônico na criação e na atualização do usuário', function (): void {
    $user = User::factory()->create([
        'clinic_id' => $this->clinic->id,
        'email' => '  Recepcao@Clinica.com.BR ',
    ]);

    expect($user->email)->toBe(CANON_LOWER);
    $this->assertDatabaseHas('users', ['id' => $user->id, 'email' => CANON_LOWER]);

    $user->update(['email' => ' OUTRO@Clinica.COM ']);

    expect($user->fresh()->email)->toBe('outro@clinica.com');
    $this->assertDatabaseHas('users', ['id' => $user->id, 'email' => 'outro@clinica.com']);
});

it('encontra a conta e reconhece o e-mail em uso a partir de qualquer caixa', function (): void {
    $users = app(UserRepositoryInterface::class);

    $user = User::factory()->create([
        'clinic_id' => $this->clinic->id,
        'email' => CANON_MIXED,
    ]);

    expect($users->findByEmail(CANON_MIXED)?->id)->toBe($user->id)
        ->and($users->findByEmail(CANON_LOWER)?->id)->toBe($user->id)
        ->and($users->findByEmail(' RECEPCAO@CLINICA.COM.BR ')?->id)->toBe($user->id)
        ->and($users->findByEmail('outra@clinica.com.br'))->toBeNull()
        ->and($users->emailExistsIncludingTrashed('RECEPCAO@Clinica.com.br'))->toBeTrue()
        ->and($users->emailExistsIncludingTrashed(CANON_MIXED, $user->id))->toBeFalse();

    $user->delete();

    expect($users->findByEmail(CANON_MIXED))->toBeNull()
        ->and($users->emailExistsIncludingTrashed('RECEPCAO@Clinica.com.br'))->toBeTrue();
});

// ─── Registro do portal ──────────────────────────────────────────────────────

it('registra o cliente novo do portal com o e-mail canônico e já devolve a sessão', function (): void {
    $this->postJson('/api/v1/portal/register', [
        'name' => 'Maria Paciente',
        'email' => ' Maria@Email.COM ',
        'password' => 'Senha@2026',
        'password_confirmation' => 'Senha@2026',
        'cpf' => '390.533.447-05',
        'clinic_id' => $this->clinic->id,
    ])
        ->assertCreated()
        ->assertJsonStructure(['data' => ['access_token', 'refresh_token', 'user']])
        ->assertJsonPath('data.user.email', 'maria@email.com');

    $this->assertDatabaseHas('users', ['email' => 'maria@email.com']);
    $this->assertDatabaseMissing('users', ['email' => 'Maria@Email.COM']);
});

it('canoniza o e-mail trocado ao reivindicar uma ficha do portal sem e-mail e sem senha', function (): void {
    $existing = User::factory()->create([
        'name' => 'Existente',
        'cpf' => '11144477735',
        'clinic_id' => $this->clinic->id,
        'email' => null,
        'password' => null,
        'is_active' => true,
    ]);
    $existing->assignRole('client');

    $this->postJson('/api/v1/portal/register', [
        'name' => 'Existente',
        'email' => 'Novo@Email.COM',
        'password' => 'Senha@2026',
        'password_confirmation' => 'Senha@2026',
        'cpf' => '111.444.777-35',
        'clinic_id' => $this->clinic->id,
    ])
        ->assertCreated()
        ->assertJsonStructure(['data' => ['access_token', 'refresh_token']]);

    $this->assertDatabaseHas('users', ['id' => $existing->id, 'email' => 'novo@email.com']);
    $this->assertDatabaseMissing('users', ['email' => 'Novo@Email.COM']);
});

it('recusa com 422 o registro do portal cujo e-mail já existe em outra caixa', function (): void {
    User::factory()->create(['clinic_id' => $this->clinic->id, 'email' => 'ocupado@email.com']);

    $this->postJson('/api/v1/portal/register', [
        'name' => 'Novo Paciente',
        'email' => 'Ocupado@Email.com',
        'password' => 'Senha@2026',
        'password_confirmation' => 'Senha@2026',
        'cpf' => '321.654.987-00',
        'clinic_id' => $this->clinic->id,
    ])
        ->assertUnprocessable()
        ->assertJsonPath('code', 'VALIDATION_ERROR')
        ->assertJsonValidationErrors('email', 'details');

    expect(User::query()->where('cpf', '321.654.987-00')->exists())->toBeFalse();
});

// ─── Cadastro de cliente pela clínica ────────────────────────────────────────

it('recusa com 422 o cliente cujo e-mail já existe em outra caixa', function (): void {
    User::factory()->create(['clinic_id' => $this->clinic->id, 'email' => 'ocupado@email.com']);

    Passport::actingAs($this->admin);

    $this->postJson('/api/v1/clients', canonClientPayload(['email' => 'Ocupado@Email.com']))
        ->assertUnprocessable()
        ->assertJsonPath('code', 'VALIDATION_ERROR')
        ->assertJsonValidationErrors('email', 'details');

    expect(User::query()->where('cpf', '52998224725')->exists())->toBeFalse();
});

it('cadastra o cliente com o e-mail canônico e deixa reeditar o próprio endereço', function (): void {
    Passport::actingAs($this->admin);

    $id = $this->postJson('/api/v1/clients', canonClientPayload(['email' => 'Maria.Souza@Email.COM']))
        ->assertCreated()
        ->assertJsonPath('data.email', 'maria.souza@email.com')
        ->json('data.id');

    $this->assertDatabaseHas('users', ['id' => $id, 'email' => 'maria.souza@email.com']);

    $this->putJson("/api/v1/clients/{$id}", canonClientPayload(['email' => 'MARIA.SOUZA@email.com']))
        ->assertOk()
        ->assertJsonPath('data.email', 'maria.souza@email.com');
});

// ─── Provisionamento de clínica pelo comando ─────────────────────────────────

it('provisiona o dono com o e-mail canônico mesmo recebendo caixa mista e espaços', function (): void {
    $this->artisan('clinic:provision', [
        'name' => 'Clínica Bem Estar',
        'document' => CANON_CNPJ,
        'owner-name' => 'Ana Dona',
        'owner-email' => '  Dona@Clinica.COM  ',
    ])
        ->expectsOutputToContain('dona@clinica.com')
        ->assertSuccessful();

    $this->assertDatabaseHas('users', ['email' => 'dona@clinica.com']);
    $this->assertDatabaseMissing('users', ['email' => '  Dona@Clinica.COM  ']);

    $owner = User::query()->where('email', 'dona@clinica.com')->sole();

    Notification::assertSentTo($owner, ClinicOnboardingNotification::class);
});

it('recusa provisionar outra clínica com o e-mail do dono em caixa diferente', function (): void {
    $this->artisan('clinic:provision', [
        'name' => 'Clínica Bem Estar',
        'document' => CANON_CNPJ,
        'owner-name' => 'Ana Dona',
        'owner-email' => 'dona@clinica.com',
    ])->assertSuccessful();

    $this->artisan('clinic:provision', [
        'name' => 'Clínica Segunda',
        'document' => CANON_CNPJ_OUTRO,
        'owner-name' => 'Ana Dona',
        'owner-email' => 'DONA@Clinica.com',
    ])
        ->expectsOutputToContain('já está em uso por outro usuário')
        ->assertFailed();

    expect(User::query()->where('email', 'dona@clinica.com')->count())->toBe(1)
        ->and(Clinic::query()->where('document', CANON_CNPJ_OUTRO)->exists())->toBeFalse();
});

// ─── Solicitação de redefinição de senha ─────────────────────────────────────

it('encontra a conta de caixa mista ao solicitar a redefinição de senha', function (): void {
    $user = User::factory()->create([
        'clinic_id' => $this->clinic->id,
        'email' => 'Ana@Clinica.com',
        'is_active' => true,
    ]);

    $this->postJson('/api/v1/auth/forgot-password', ['email' => 'ANA@CLINICA.COM'])->assertOk();

    Notification::assertSentToTimes($user, PasswordResetNotification::class, 1);

    expect(
        DB::table('invitation_tokens')
            ->where('user_id', $user->id)
            ->where('context', InvitationContext::PASSWORD_RESET->value)
            ->count()
    )->toBe(1);
});
