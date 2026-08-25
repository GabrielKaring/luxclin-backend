<?php

declare(strict_types=1);

use App\Enums\InvitationContext;
use App\Models\Clinic;
use App\Models\User;
use App\Notifications\PasswordChangedNotification;
use App\Notifications\PasswordResetNotification;
use App\Repositories\Contracts\InvitationTokenRepositoryInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Illuminate\Testing\TestResponse;
use Spatie\Permission\PermissionRegistrar;
use Tests\Support\PassportProxyClient;

uses(RefreshDatabase::class);

const RESET_URL = '/api/v1/auth/reset-password';

const RESET_LINK_REFUSED = 'Link inválido ou expirado. Solicite uma nova redefinição de senha.';

const RESET_OLD_PASSWORD = 'SenhaAntiga@2026';

const RESET_NEW_PASSWORD = 'SenhaNova@2026';

function resetStoreToken(User $user, string $token, ?Carbon $expiresAt = null, ?InvitationContext $context = null): void
{
    app(InvitationTokenRepositoryInterface::class)->store(
        $user->id,
        $context ?? InvitationContext::PASSWORD_RESET,
        $token,
        $expiresAt ?? now()->addMinutes(15),
    );
}

function resetPost(string $token, string $password = RESET_NEW_PASSWORD, ?string $confirmation = null): TestResponse
{
    return test()->postJson(RESET_URL, [
        'token' => $token,
        'password' => $password,
        'password_confirmation' => $confirmation ?? $password,
    ]);
}

function resetLogin(string $email, string $password): TestResponse
{
    app('auth')->forgetGuards();

    return test()->postJson('/api/v1/auth/login', ['email' => $email, 'password' => $password]);
}

/**
 * Token em claro do link enviado pelo fluxo real de solicitação: o banco guarda só
 * o resumo, então o valor tem de ser lido de onde o dono da conta o leria.
 */
function resetTokenFromMail(User $user): string
{
    $token = '';

    Notification::assertSentTo(
        $user,
        PasswordResetNotification::class,
        function (PasswordResetNotification $notification) use (&$token): bool {
            parse_str((string) parse_url((string) $notification->toMail()->actionUrl, PHP_URL_QUERY), $query);
            $token = (string) ($query['token'] ?? '');

            return true;
        },
    );

    return $token;
}

function resetTokenRows(User $user): Collection
{
    return DB::table('invitation_tokens')
        ->where('user_id', $user->id)
        ->where('context', InvitationContext::PASSWORD_RESET->value)
        ->get();
}

beforeEach(function (): void {
    Carbon::setTestNow('2026-08-20 09:00:00');

    $this->clinic = Clinic::factory()->create();
    app(PermissionRegistrar::class)->setPermissionsTeamId($this->clinic->id);
    PassportProxyClient::configure();

    $this->user = User::factory()->create([
        'clinic_id' => $this->clinic->id,
        'email' => 'ana@clinica.com',
        'password' => RESET_OLD_PASSWORD,
        'is_active' => true,
    ]);
});

// ─── Conclusão da redefinição ────────────────────────────────────────────────

it('conclui a redefinição pelo link do e-mail e a nova senha passa a valer no login', function (): void {
    Notification::fake();

    $this->postJson('/api/v1/auth/forgot-password', ['email' => 'ana@clinica.com'])->assertOk();

    $token = resetTokenFromMail($this->user);

    expect($token)->not->toBeEmpty();

    resetPost($token)
        ->assertOk()
        ->assertJsonPath('data.message', 'Senha redefinida com sucesso.');

    Notification::assertSentToTimes($this->user, PasswordChangedNotification::class, 1);

    expect(resetTokenRows($this->user)->sole()->used_at)->not->toBeNull();

    resetLogin('ana@clinica.com', RESET_NEW_PASSWORD)
        ->assertOk()
        ->assertJsonStructure(['data' => ['access_token', 'refresh_token']]);

    resetLogin('ana@clinica.com', RESET_OLD_PASSWORD)
        ->assertUnauthorized()
        ->assertJsonPath('code', 'INVALID_CREDENTIALS');
});

it('grava a nova senha em resumo e não a registra no histórico de atividade', function (): void {
    resetStoreToken($this->user, 'token-valido');

    resetPost('token-valido')->assertOk();

    $stored = (string) $this->user->fresh()->password;

    expect($stored)->not->toBe(RESET_NEW_PASSWORD)
        ->and(Hash::check(RESET_NEW_PASSWORD, $stored))->toBeTrue()
        ->and(Hash::check(RESET_OLD_PASSWORD, $stored))->toBeFalse();

    expect(DB::table('users')->where('password', RESET_NEW_PASSWORD)->count())->toBe(0);

    $activity = DB::table('activity_log')->pluck('properties')->map(fn ($value): string => (string) $value)->implode("\n");

    expect($activity)->toContain('ana@clinica.com')
        ->and($activity)->not->toContain(RESET_NEW_PASSWORD)
        ->and($activity)->not->toContain($stored)
        ->and($activity)->not->toContain('password');
});

it('não deixa o link consumido servir de novo nem sobrescrever a senha já gravada', function (): void {
    Notification::fake();

    resetStoreToken($this->user, 'token-valido');

    resetPost('token-valido', RESET_NEW_PASSWORD)->assertOk();

    resetPost('token-valido', 'OutraSenha@2026')
        ->assertUnprocessable()
        ->assertJsonPath('error', true)
        ->assertJsonPath('code', 'VALIDATION_ERROR')
        ->assertJsonPath('details.token', [RESET_LINK_REFUSED]);

    expect(Hash::check(RESET_NEW_PASSWORD, (string) $this->user->fresh()->password))->toBeTrue();

    resetLogin('ana@clinica.com', 'OutraSenha@2026')->assertUnauthorized();
    resetLogin('ana@clinica.com', RESET_NEW_PASSWORD)->assertOk();

    Notification::assertSentToTimes($this->user, PasswordChangedNotification::class, 1);
});

// ─── Links que não valem ─────────────────────────────────────────────────────

dataset('links recusados', [
    'expirado' => [
        function (): string {
            resetStoreToken(test()->user, 'token-expirado', now()->subSecond());

            return 'token-expirado';
        },
    ],
    'inexistente' => [
        fn (): string => 'token-que-nunca-existiu',
    ],
    'já usado' => [
        function (): string {
            resetStoreToken(test()->user, 'token-usado');
            DB::table('invitation_tokens')->update(['used_at' => now()]);

            return 'token-usado';
        },
    ],
    'emitido para o cadastro da clínica' => [
        function (): string {
            resetStoreToken(test()->user, 'token-de-onboarding', now()->addHours(24), InvitationContext::CLINIC_ONBOARDING);

            return 'token-de-onboarding';
        },
    ],
    'do convite de usuário interno' => [
        fn (): string => Password::broker('invites')->createToken(test()->user),
    ],
    'de conta desativada depois da emissão' => [
        function (): string {
            resetStoreToken(test()->user, 'token-de-desativado');
            test()->user->forceFill(['is_active' => false])->save();

            return 'token-de-desativado';
        },
    ],
    'de conta excluída' => [
        function (): string {
            resetStoreToken(test()->user, 'token-de-excluido');
            test()->user->delete();

            return 'token-de-excluido';
        },
    ],
]);

it('recusa o link que não vale e mantém a senha anterior valendo', function (Closure $arrange): void {
    Notification::fake();

    $token = $arrange();
    $senhaAntes = (string) $this->user->fresh()?->password;

    resetPost($token)
        ->assertUnprocessable()
        ->assertJsonPath('error', true)
        ->assertJsonPath('code', 'VALIDATION_ERROR')
        ->assertJsonPath('details.token', [RESET_LINK_REFUSED]);

    expect((string) $this->user->fresh()?->password)->toBe($senhaAntes);

    Notification::assertNotSentTo($this->user, PasswordChangedNotification::class);
})->with('links recusados');

it('não muda o que o login com a senha atual responde ao recusar o link', function (Closure $arrange): void {
    $token = $arrange();
    $contaViva = ! $this->user->fresh()->trashed() && $this->user->fresh()->is_active;

    $antes = resetLogin('ana@clinica.com', RESET_OLD_PASSWORD);

    resetPost($token)->assertUnprocessable();

    $depois = resetLogin('ana@clinica.com', RESET_OLD_PASSWORD);

    expect($depois->getStatusCode())->toBe($antes->getStatusCode());

    if ($contaViva) {
        $depois->assertOk()->assertJsonStructure(['data' => ['access_token']]);
    } else {
        $depois->assertUnauthorized()->assertJsonPath('code', 'INVALID_CREDENTIALS');
    }

    resetLogin('ana@clinica.com', RESET_NEW_PASSWORD)->assertUnauthorized();
})->with('links recusados');

it('não deixa o link de uma conta redefinir a senha de outra', function (): void {
    Notification::fake();

    $outra = User::factory()->create([
        'clinic_id' => $this->clinic->id,
        'email' => 'bruno@clinica.com',
        'password' => RESET_OLD_PASSWORD,
        'is_active' => true,
    ]);

    resetStoreToken($this->user, 'token-da-ana');

    resetPost('token-da-ana')->assertOk();

    expect(Hash::check(RESET_NEW_PASSWORD, (string) $outra->fresh()->password))->toBeFalse();

    resetLogin('bruno@clinica.com', RESET_NEW_PASSWORD)->assertUnauthorized();
    resetLogin('bruno@clinica.com', RESET_OLD_PASSWORD)->assertOk();

    Notification::assertSentToTimes($this->user, PasswordChangedNotification::class, 1);
    Notification::assertNotSentTo($outra, PasswordChangedNotification::class);
});

// ─── Conta desativada entre a emissão do link e o uso ────────────────────────

it('recusa o link da conta desativada sem se distinguir do link expirado ou inexistente', function (): void {
    Notification::fake();

    resetStoreToken($this->user, 'token-expirado', now()->subSecond());
    resetStoreToken($this->user, 'token-valido');

    $expirado = resetPost('token-expirado');
    $inexistente = resetPost('token-que-nunca-existiu');

    $this->user->forceFill(['is_active' => false])->save();

    $desativada = resetPost('token-valido');

    expect($desativada->getStatusCode())->toBe($expirado->getStatusCode())
        ->and($desativada->getStatusCode())->toBe($inexistente->getStatusCode())
        ->and($desativada->getContent())->toBe($expirado->getContent())
        ->and($desativada->getContent())->toBe($inexistente->getContent());

    $desativada->assertUnprocessable()->assertJsonPath('details.token', [RESET_LINK_REFUSED]);

    expect($desativada->json('details.token.0'))->not->toContain('desativ')
        ->and($desativada->json())->not->toHaveKey('data');

    Notification::assertNotSentTo($this->user, PasswordChangedNotification::class);
});

it('não queima o link ao recusá-lo por conta desativada, e ele volta a valer quando a conta é reativada', function (): void {
    resetStoreToken($this->user, 'token-de-desativado');
    $this->user->forceFill(['is_active' => false])->save();

    resetPost('token-de-desativado')
        ->assertUnprocessable()
        ->assertJsonPath('details.token', [RESET_LINK_REFUSED]);

    expect(resetTokenRows($this->user)->sole()->used_at)->toBeNull()
        ->and(Hash::check(RESET_OLD_PASSWORD, (string) $this->user->fresh()->password))->toBeTrue();

    resetLogin('ana@clinica.com', RESET_OLD_PASSWORD)
        ->assertUnauthorized()
        ->assertJsonPath('code', 'INVALID_CREDENTIALS');

    $this->user->forceFill(['is_active' => true])->save();

    resetPost('token-de-desativado')
        ->assertOk()
        ->assertJsonPath('data.message', 'Senha redefinida com sucesso.');

    expect(resetTokenRows($this->user)->sole()->used_at)->not->toBeNull();

    resetLogin('ana@clinica.com', RESET_NEW_PASSWORD)
        ->assertOk()
        ->assertJsonStructure(['data' => ['access_token']]);
});

it('não devolve a validade do link junto com a reativação da conta', function (): void {
    resetStoreToken($this->user, 'token-de-desativado');
    $this->user->forceFill(['is_active' => false])->save();

    resetPost('token-de-desativado')->assertUnprocessable();

    $this->travelTo(Carbon::parse('2026-08-20 09:15:01'));
    $this->user->forceFill(['is_active' => true])->save();

    resetPost('token-de-desativado')
        ->assertUnprocessable()
        ->assertJsonPath('details.token', [RESET_LINK_REFUSED]);

    expect(Hash::check(RESET_OLD_PASSWORD, (string) $this->user->fresh()->password))->toBeTrue();

    resetLogin('ana@clinica.com', RESET_NEW_PASSWORD)->assertUnauthorized();
});

// ─── Confirmação do e-mail ───────────────────────────────────────────────────

it('confirma o e-mail da conta ao concluir a redefinição', function (): void {
    $this->user->forceFill(['email_verified_at' => null])->save();

    expect($this->user->fresh()->email_verified_at)->toBeNull();

    resetStoreToken($this->user, 'token-valido');

    resetPost('token-valido')->assertOk();

    expect($this->user->fresh()->email_verified_at?->toDateTimeString())->toBe('2026-08-20 09:00:00');
});

it('deixa o e-mail sem confirmação quando o link é recusado', function (Closure $arrange): void {
    $this->user->forceFill(['email_verified_at' => null])->save();

    $token = $arrange();

    resetPost($token)->assertUnprocessable();

    expect($this->user->fresh()->email_verified_at)->toBeNull();
})->with('links recusados');

// ─── Payload recusado ────────────────────────────────────────────────────────

it('recusa o payload inválido apontando o campo e preservando a senha', function (array $payload, array $campos): void {
    Notification::fake();

    resetStoreToken($this->user, 'token-valido');

    $this->postJson(RESET_URL, $payload)
        ->assertUnprocessable()
        ->assertJsonPath('code', 'VALIDATION_ERROR')
        ->assertJsonStructure(['details' => $campos]);

    expect(Hash::check(RESET_OLD_PASSWORD, (string) $this->user->fresh()->password))->toBeTrue()
        ->and(resetTokenRows($this->user)->sole()->used_at)->toBeNull();

    Notification::assertNotSentTo($this->user, PasswordChangedNotification::class);
})->with([
    'sem nada' => [[], ['token', 'password']],
    'token ausente' => [['password' => RESET_NEW_PASSWORD, 'password_confirmation' => RESET_NEW_PASSWORD], ['token']],
    'token vazio' => [['token' => '', 'password' => RESET_NEW_PASSWORD, 'password_confirmation' => RESET_NEW_PASSWORD], ['token']],
    'token em lista' => [['token' => ['token-valido'], 'password' => RESET_NEW_PASSWORD, 'password_confirmation' => RESET_NEW_PASSWORD], ['token']],
    'senha ausente' => [['token' => 'token-valido'], ['password']],
    'senha com sete caracteres' => [['token' => 'token-valido', 'password' => 'Sete123', 'password_confirmation' => 'Sete123'], ['password']],
    'confirmação divergente' => [['token' => 'token-valido', 'password' => RESET_NEW_PASSWORD, 'password_confirmation' => 'OutraSenha@2026'], ['password']],
    'confirmação ausente' => [['token' => 'token-valido', 'password' => RESET_NEW_PASSWORD], ['password']],
]);

it('aceita a senha no limite de oito caracteres', function (): void {
    resetStoreToken($this->user, 'token-valido');

    resetPost('token-valido', 'Oito@123')->assertOk();

    resetLogin('ana@clinica.com', 'Oito@123')->assertOk();
});

it('explica em português o que fazer quando o campo obrigatório falta', function (): void {
    $this->postJson(RESET_URL, [])
        ->assertUnprocessable()
        ->assertJsonPath('details.token', ['O link de redefinição é obrigatório.'])
        ->assertJsonPath('details.password', ['A nova senha é obrigatória.']);

    resetStoreToken($this->user, 'token-valido');

    $this->postJson(RESET_URL, [
        'token' => 'token-valido',
        'password' => RESET_NEW_PASSWORD,
        'password_confirmation' => 'divergente@2026',
    ])
        ->assertUnprocessable()
        ->assertJsonPath('details.password', ['A confirmação não corresponde à nova senha.']);
});

it('não pede o e-mail nem se deixa guiar pelo que vier no lugar dele', function (): void {
    resetStoreToken($this->user, 'token-valido');

    $this->postJson(RESET_URL, [
        'token' => 'token-valido',
        'email' => 'bruno@clinica.com',
        'password' => RESET_NEW_PASSWORD,
        'password_confirmation' => RESET_NEW_PASSWORD,
    ])->assertOk();

    expect(Hash::check(RESET_NEW_PASSWORD, (string) $this->user->fresh()->password))->toBeTrue();
});

// ─── Tentativas repetidas ────────────────────────────────────────────────────

it('atende a sexta tentativa do mesmo IP no minuto em vez de barrar por teto', function (): void {
    resetStoreToken($this->user, 'token-valido');

    foreach (range(1, 5) as $i) {
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.10'])
            ->postJson(RESET_URL, [
                'token' => "tentativa-{$i}",
                'password' => RESET_NEW_PASSWORD,
                'password_confirmation' => RESET_NEW_PASSWORD,
            ])
            ->assertUnprocessable();
    }

    $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.10'])
        ->postJson(RESET_URL, [
            'token' => 'token-valido',
            'password' => RESET_NEW_PASSWORD,
            'password_confirmation' => RESET_NEW_PASSWORD,
        ])
        ->assertOk();
});

// ─── Redefinição de quem usa o portal ────────────────────────────────────────

it('redefine a senha do papel client pela mesma borda, sem abrir a área interna', function (): void {
    $cliente = User::factory()->create([
        'clinic_id' => $this->clinic->id,
        'email' => 'paciente@email.com',
        'password' => RESET_OLD_PASSWORD,
        'is_active' => true,
    ]);
    $cliente->assignRole('client');

    resetStoreToken($cliente, 'token-do-cliente');

    resetPost('token-do-cliente')
        ->assertOk()
        ->assertJsonPath('data.message', 'Senha redefinida com sucesso.');

    $sessao = resetLogin('paciente@email.com', RESET_NEW_PASSWORD)
        ->assertOk()
        ->json('data');

    $this->withToken($sessao['access_token'])
        ->getJson('/api/v1/rooms')
        ->assertForbidden()
        ->assertJsonPath('code', 'FORBIDDEN');

    app('auth')->forgetGuards();

    $this->withToken($sessao['access_token'])
        ->getJson('/api/v1/portal/procedures')
        ->assertOk();
});
