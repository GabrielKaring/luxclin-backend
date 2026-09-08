<?php

declare(strict_types=1);

use App\Enums\InvitationContext;
use App\Enums\OnboardingStep;
use App\Models\Clinic;
use App\Models\User;
use App\Repositories\Contracts\InvitationTokenRepositoryInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Laravel\Passport\Passport;
use Spatie\Permission\PermissionRegistrar;
use Tests\Support\PassportProxyClient;

uses(RefreshDatabase::class);

const POLICY_CURRENT_PASSWORD = 'SenhaAtual@2026';

const POLICY_MIXED_CASE_MESSAGE = 'A senha deve conter ao menos uma letra maiúscula e uma minúscula.';

const POLICY_WEAK_PASSWORD = 'senha@2026';

function policyReset(string $password): TestResponse
{
    $token = Str::random(64);

    app(InvitationTokenRepositoryInterface::class)->store(
        test()->user->id,
        InvitationContext::PASSWORD_RESET,
        $token,
        now()->addMinutes(15),
    );

    app('auth')->forgetGuards();

    return test()->postJson('/api/v1/auth/reset-password', [
        'token' => $token,
        'password' => $password,
        'password_confirmation' => $password,
    ]);
}

function policySetPassword(string $password): TestResponse
{
    $convidado = User::factory()->create([
        'clinic_id' => test()->clinic->id,
        'email' => 'convidado@luxclin.app.br',
        'email_verified_at' => null,
    ]);

    return test()->postJson('/api/v1/auth/set-password', [
        'token' => Password::broker('invites')->createToken($convidado),
        'email' => 'convidado@luxclin.app.br',
        'password' => $password,
        'password_confirmation' => $password,
    ]);
}

function policyChangePassword(string $password): TestResponse
{
    Passport::actingAs(test()->user);

    return test()->postJson('/api/v1/auth/change-password', [
        'current_password' => POLICY_CURRENT_PASSWORD,
        'password' => $password,
        'password_confirmation' => $password,
    ]);
}

function policyOnboardingPassword(string $password): TestResponse
{
    $clinica = Clinic::factory()->create([
        'onboarding_step' => OnboardingStep::SettingPassword,
        'onboarding_completed_at' => null,
    ]);

    app(PermissionRegistrar::class)->setPermissionsTeamId($clinica->id);

    $owner = User::factory()->unverified()->create(['clinic_id' => $clinica->id]);
    $owner->assignRole('owner');

    Passport::actingAs($owner);

    return test()->postJson('/api/v1/onboarding/password', [
        'password' => $password,
        'password_confirmation' => $password,
    ]);
}

function policyPortalRegister(string $password, string $email = 'novo@email.com'): TestResponse
{
    app('auth')->forgetGuards();

    return test()->postJson('/api/v1/portal/register', [
        'name' => 'Joana Paciente',
        'email' => $email,
        'password' => $password,
        'password_confirmation' => $password,
        'cpf' => '987.654.321-00',
        'phone' => '(48) 99999-0009',
        'clinic_id' => test()->clinic->id,
    ]);
}

beforeEach(function (): void {
    $this->clinic = Clinic::factory()->create();
    app(PermissionRegistrar::class)->setPermissionsTeamId($this->clinic->id);
    PassportProxyClient::configure();

    $this->user = User::factory()->create([
        'clinic_id' => $this->clinic->id,
        'email' => 'ana@clinica.com',
        'password' => POLICY_CURRENT_PASSWORD,
        'is_active' => true,
    ]);
});

// ─── Classes de caractere exigidas ───────────────────────────────────────────

dataset('senhas fora da política', [
    'sem símbolo' => ['batatinhA123', 'A senha deve conter ao menos um símbolo.'],
    'sem maiúscula' => ['senha@2026', POLICY_MIXED_CASE_MESSAGE],
    'sem minúscula' => ['SENHA@2026', POLICY_MIXED_CASE_MESSAGE],
    'sem número' => ['SenhaForte@', 'A senha deve conter ao menos um número.'],
    'só números' => ['12345678', POLICY_MIXED_CASE_MESSAGE],
]);

it('recusa a senha que não cumpre a política e diz em português o que falta', function (string $senha, string $mensagem): void {
    $resposta = policyReset($senha)
        ->assertUnprocessable()
        ->assertJsonPath('error', true)
        ->assertJsonPath('code', 'VALIDATION_ERROR');

    expect($resposta->json('details.password'))->toContain($mensagem);

    expect(Hash::check(POLICY_CURRENT_PASSWORD, (string) $this->user->fresh()->password))->toBeTrue();
})->with('senhas fora da política');

it('aceita a senha que cumpre a política', function (string $senha): void {
    policyReset($senha)->assertOk();

    expect(Hash::check($senha, (string) $this->user->fresh()->password))->toBeTrue();
})->with([
    'no mínimo de oito caracteres' => 'Ab1@5678',
    'com acento no meio' => 'Senhá@2026',
    'longa, com símbolo no fim' => 'batatinhA123#',
]);

it('recusa a senha de sete caracteres e aceita a de oito', function (): void {
    policyReset('Ab1@567')->assertUnprocessable();

    expect(Hash::check(POLICY_CURRENT_PASSWORD, (string) $this->user->fresh()->password))->toBeTrue();

    policyReset('Ab1@5678')->assertOk();
});

// ─── Teto do bcrypt, medido em bytes ─────────────────────────────────────────

it('aceita a senha que ocupa exatamente o teto de setenta e dois bytes', function (): void {
    $senha = 'A1@'.str_repeat('a', 69);

    expect(strlen($senha))->toBe(72);

    policyReset($senha)->assertOk();

    expect(Hash::check($senha, (string) $this->user->fresh()->password))->toBeTrue();
});

it('recusa a senha que passa um byte do teto', function (): void {
    $senha = 'A1@'.str_repeat('a', 70);

    expect(strlen($senha))->toBe(73);

    policyReset($senha)->assertUnprocessable()->assertJsonPath('code', 'VALIDATION_ERROR');

    expect(Hash::check(POLICY_CURRENT_PASSWORD, (string) $this->user->fresh()->password))->toBeTrue();
});

it('conta a letra acentuada como mais de um byte ao aplicar o teto', function (): void {
    $senha = 'A1@'.str_repeat('á', 40);

    expect(strlen($senha))->toBeGreaterThan(72)
        ->and(mb_strlen($senha))->toBeLessThan(72);

    policyReset($senha)->assertUnprocessable();

    expect(Hash::check(POLICY_CURRENT_PASSWORD, (string) $this->user->fresh()->password))->toBeTrue();
});

it('aceita a senha acentuada que cabe no teto em bytes', function (): void {
    $senha = 'A1@'.str_repeat('á', 30);

    expect(strlen($senha))->toBeLessThanOrEqual(72);

    policyReset($senha)->assertOk();
});

// ─── A mesma política nas cinco bordas que gravam senha ──────────────────────

it('recusa a senha fraca na conclusão da redefinição', function (): void {
    $resposta = policyReset(POLICY_WEAK_PASSWORD)->assertUnprocessable();

    expect($resposta->json('details.password'))->toContain(POLICY_MIXED_CASE_MESSAGE)
        ->and(DB::table('invitation_tokens')->whereNotNull('used_at')->count())->toBe(0);
});

it('recusa a senha fraca na definição de senha do convite', function (): void {
    $resposta = policySetPassword(POLICY_WEAK_PASSWORD)->assertUnprocessable();

    expect($resposta->json('details.password'))->toContain(POLICY_MIXED_CASE_MESSAGE)
        ->and(User::where('email', 'convidado@luxclin.app.br')->first()->email_verified_at)->toBeNull();
});

it('recusa a senha fraca na troca feita pela conta autenticada', function (): void {
    $resposta = policyChangePassword(POLICY_WEAK_PASSWORD)->assertUnprocessable();

    expect($resposta->json('details.password'))->toContain(POLICY_MIXED_CASE_MESSAGE)
        ->and(Hash::check(POLICY_CURRENT_PASSWORD, (string) $this->user->fresh()->password))->toBeTrue();
});

it('recusa a senha fraca no passo de senha do cadastro da clínica', function (): void {
    $resposta = policyOnboardingPassword(POLICY_WEAK_PASSWORD)->assertUnprocessable();

    expect($resposta->json('details.password'))->toContain(POLICY_MIXED_CASE_MESSAGE);
});

it('recusa a senha fraca no registro público do portal', function (): void {
    $resposta = policyPortalRegister(POLICY_WEAK_PASSWORD)->assertUnprocessable();

    expect($resposta->json('details.password'))->toContain(POLICY_MIXED_CASE_MESSAGE);

    $this->assertDatabaseMissing('users', ['email' => 'novo@email.com']);
});

it('aceita no registro público do portal a senha que cumpre a política', function (): void {
    policyPortalRegister('Senha@2026')->assertCreated();

    $this->assertDatabaseHas('users', ['email' => 'novo@email.com']);
});

it('aplica o teto de bytes também no registro público do portal', function (): void {
    policyPortalRegister('A1@'.str_repeat('á', 40))->assertUnprocessable();

    $this->assertDatabaseMissing('users', ['email' => 'novo@email.com']);
});

// ─── O login fica de fora da política ────────────────────────────────────────

it('deixa entrar a conta cuja senha antiga não cumpriria a política de hoje', function (): void {
    User::factory()->create([
        'clinic_id' => $this->clinic->id,
        'email' => 'legado@clinica.com',
        'password' => POLICY_WEAK_PASSWORD,
        'is_active' => true,
    ]);

    $this->postJson('/api/v1/auth/login', [
        'email' => 'legado@clinica.com',
        'password' => POLICY_WEAK_PASSWORD,
    ])
        ->assertOk()
        ->assertJsonStructure(['data' => ['access_token', 'refresh_token']]);
});

it('responde credencial inválida, e não erro de validação, ao login com senha fora da política', function (): void {
    $this->postJson('/api/v1/auth/login', [
        'email' => 'ana@clinica.com',
        'password' => str_repeat('a', 200),
    ])
        ->assertUnauthorized()
        ->assertJsonPath('code', 'INVALID_CREDENTIALS');
});

// ─── Consulta de vazamento restrita à produção ───────────────────────────────

it('não consulta o serviço de vazamento fora da produção', function (): void {
    expect(app()->environment())->toBe('testing');

    policyReset('Password@123')->assertOk();

    expect(Hash::check('Password@123', (string) $this->user->fresh()->password))->toBeTrue();
});
