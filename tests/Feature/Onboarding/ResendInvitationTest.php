<?php

declare(strict_types=1);

use App\Enums\OnboardingStep;
use App\Models\Clinic;
use App\Models\UndeliverableAddress;
use App\Models\User;
use App\Notifications\ClinicOnboardingNotification;
use App\Services\Clinic\ClinicProvisioningService;
use App\Services\Mail\Contracts\MxResolverInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use Spatie\Permission\PermissionRegistrar;
use Tests\Support\PassportProxyClient;

uses(RefreshDatabase::class);

const RESEND_URL = '/api/v1/onboarding/resend';

const RESEND_SESSION_URL = '/api/v1/onboarding/session';

const RESEND_CNPJ = '11222333000181';

function resendClinic(OnboardingStep $step = OnboardingStep::SettingPassword): Clinic
{
    return Clinic::factory()->create([
        'onboarding_step' => $step,
        'onboarding_completed_at' => $step->isCompleted() ? now() : null,
    ]);
}

function resendUserOf(Clinic $clinic, string $email, string $role = 'owner', array $attributes = []): User
{
    app(PermissionRegistrar::class)->setPermissionsTeamId($clinic->id);

    $user = User::factory()->unverified()->create(array_merge([
        'clinic_id' => $clinic->id,
        'email' => $email,
    ], $attributes));

    $user->assignRole($role);

    return $user;
}

/**
 * Token em claro do último convite enviado ao owner: o banco só guarda o hash,
 * então o link precisa ser lido de onde o owner o leria.
 */
function resendIssuedToken(User $owner): string
{
    $urls = [];

    Notification::assertSentTo(
        $owner,
        ClinicOnboardingNotification::class,
        function (ClinicOnboardingNotification $notification) use (&$urls): bool {
            $urls[] = (string) $notification->toMail()->actionUrl;

            return true;
        },
    );

    parse_str((string) parse_url((string) end($urls), PHP_URL_QUERY), $query);

    return $query['token'];
}

function resendFrom(string $ip, string $email): TestResponse
{
    return test()->withServerVariables(['REMOTE_ADDR' => $ip])->postJson(RESEND_URL, ['email' => $email]);
}

function pendingInvitationsOf(User $user): int
{
    return DB::table('invitation_tokens')->where('user_id', $user->id)->whereNull('used_at')->count();
}

function pendingInvitationRowOf(User $user): ?object
{
    return DB::table('invitation_tokens')->where('user_id', $user->id)->whereNull('used_at')->first();
}

beforeEach(function (): void {
    $this->freezeTime();
    Notification::fake();
    PassportProxyClient::configure();

    $this->clinic = resendClinic();
    $this->owner = resendUserOf($this->clinic, 'ana@clinica.com');
});

it('recusa e-mail cujo domínio não publica servidor de e-mail, sem consultar o owner nem notificar', function (): void {
    app(MxResolverInterface::class)->withoutMx('semmx.app.br');

    $this->postJson(RESEND_URL, ['email' => 'dono@semmx.app.br'])
        ->assertUnprocessable()
        ->assertJsonPath('code', 'VALIDATION_ERROR');

    Notification::assertNothingSent();
});

// ─── Reenvio pedido por quem tem o cadastro pendente ─────────────────────────

it('aceita o pedido sem autenticação e notifica o owner com um link que abre a sessão dele', function (): void {
    $this->postJson(RESEND_URL, ['email' => 'ana@clinica.com'])
        ->assertOk()
        ->assertJsonStructure(['data' => ['message']]);

    expect(pendingInvitationsOf($this->owner))->toBe(1);

    $session = $this->postJson(RESEND_SESSION_URL, ['token' => resendIssuedToken($this->owner)])
        ->assertOk()
        ->json('data');

    $this->withToken($session['access_token'])
        ->getJson('/api/v1/me')
        ->assertOk()
        ->assertJsonPath('data.id', $this->owner->id)
        ->assertJsonPath('data.clinic_id', $this->clinic->id);
});

// ─── Owner que abriu o link e perdeu a sessão antes de definir a senha ───────

it('reenvia ao owner que consumiu o link sem concluir o cadastro um convite que abre a sessão dele', function (): void {
    $provisioned = app(ClinicProvisioningService::class)
        ->provision('Clínica Bem Estar', RESEND_CNPJ, 'Ana Dona', 'dona@clinica.com');

    parse_str((string) parse_url($provisioned->invitationUrl, PHP_URL_QUERY), $primeiro);
    $this->postJson(RESEND_SESSION_URL, ['token' => $primeiro['token']])->assertOk();

    $this->postJson(RESEND_URL, ['email' => 'dona@clinica.com'])->assertOk();

    expect(pendingInvitationsOf($provisioned->owner))->toBe(1);

    $session = $this->postJson(RESEND_SESSION_URL, ['token' => resendIssuedToken($provisioned->owner)])
        ->assertOk()
        ->json('data');

    $this->withToken($session['access_token'])
        ->getJson('/api/v1/me')
        ->assertOk()
        ->assertJsonPath('data.id', $provisioned->owner->id)
        ->assertJsonPath('data.pending_activation', true);
});

// ─── O convite anterior morre no reenvio ─────────────────────────────────────

it('invalida o convite anterior ao emitir o novo', function (): void {
    $provisioned = app(ClinicProvisioningService::class)
        ->provision('Clínica Bem Estar', RESEND_CNPJ, 'Ana Dona', 'dona@clinica.com');

    parse_str((string) parse_url($provisioned->invitationUrl, PHP_URL_QUERY), $primeiro);

    $this->postJson(RESEND_URL, ['email' => 'dona@clinica.com'])->assertOk();

    $this->postJson(RESEND_SESSION_URL, ['token' => $primeiro['token']])
        ->assertUnprocessable()
        ->assertJsonPath('code', 'VALIDATION_ERROR');
});

// ─── Endereço que o provedor devolveu ─────────────────────────────────────────

it('preserva o convite pendente idêntico e não notifica ao pedir reenvio com o endereço bloqueado', function (): void {
    $this->postJson(RESEND_URL, ['email' => 'ana@clinica.com'])->assertOk();
    $antes = pendingInvitationRowOf($this->owner);

    UndeliverableAddress::factory()->create(['address' => 'ana@clinica.com']);

    $bloqueado = $this->postJson(RESEND_URL, ['email' => 'ana@clinica.com']);
    $semEfeito = $this->postJson(RESEND_URL, ['email' => 'ninguem@clinica.com']);

    expect($bloqueado->getStatusCode())->toBe($semEfeito->getStatusCode())
        ->and($bloqueado->json())->toBe($semEfeito->json());

    $depois = pendingInvitationRowOf($this->owner);

    expect($depois->token_hash)->toBe($antes->token_hash)
        ->and($depois->expires_at)->toBe($antes->expires_at)
        ->and(pendingInvitationsOf($this->owner))->toBe(1);

    Notification::assertSentToTimes($this->owner, ClinicOnboardingNotification::class, 1);
});

it('reenvia normalmente quando o único registro do endereço já está com o prazo vencido', function (): void {
    UndeliverableAddress::factory()->expired()->create(['address' => 'ana@clinica.com']);

    $this->postJson(RESEND_URL, ['email' => 'ana@clinica.com'])->assertOk();

    Notification::assertSentTo($this->owner, ClinicOnboardingNotification::class);
    expect(pendingInvitationsOf($this->owner))->toBe(1);
});

// ─── Caminhos silenciosos: mesma resposta, nada emitido ──────────────────────

dataset('pedidos sem efeito', [
    'e-mail desconhecido' => [
        fn (): string => 'ninguem@clinica.com',
    ],
    'usuário que não é owner' => [
        function (): string {
            resendUserOf(resendClinic(), 'recepcao@clinica.com', 'receptionist');

            return 'recepcao@clinica.com';
        },
    ],
    'owner desativado' => [
        function (): string {
            resendUserOf(resendClinic(), 'inativo@clinica.com', 'owner', ['is_active' => false]);

            return 'inativo@clinica.com';
        },
    ],
    'owner sem clínica' => [
        function (): string {
            resendUserOf(resendClinic(), 'sem-clinica@clinica.com')->update(['clinic_id' => null]);

            return 'sem-clinica@clinica.com';
        },
    ],
    'cadastro já concluído' => [
        function (): string {
            resendUserOf(resendClinic(OnboardingStep::Completed), 'pronto@clinica.com');

            return 'pronto@clinica.com';
        },
    ],
]);

it('não notifica nem emite convite no pedido sem efeito, e responde como ao bem-sucedido', function (Closure $arrange): void {
    $semEfeito = $this->postJson(RESEND_URL, ['email' => $arrange()])->assertOk();

    Notification::assertNothingSent();
    expect(DB::table('invitation_tokens')->count())->toBe(0);

    $comEfeito = $this->postJson(RESEND_URL, ['email' => 'ana@clinica.com']);

    expect($semEfeito->getStatusCode())->toBe($comEfeito->getStatusCode())
        ->and($semEfeito->json())->toBe($comEfeito->json());
})->with('pedidos sem efeito');

// ─── Validação do payload ────────────────────────────────────────────────────

it('recusa o pedido com e-mail malformado', function (mixed $email): void {
    $this->postJson(RESEND_URL, ['email' => $email])
        ->assertUnprocessable()
        ->assertJsonPath('code', 'VALIDATION_ERROR')
        ->assertJsonStructure(['details' => ['email']]);
})->with([
    'ausente' => [null],
    'sem arroba' => ['ana.clinica.com'],
]);

// ─── Teto de pedidos ─────────────────────────────────────────────────────────

it('bloqueia o sexto pedido do mesmo IP dentro do minuto, no formato de erro da API', function (): void {
    foreach (range(1, 5) as $i) {
        resendFrom('203.0.113.10', "alvo{$i}@clinica.com")->assertOk();
    }

    $response = resendFrom('203.0.113.10', 'alvo6@clinica.com');

    $response->assertStatus(429)
        ->assertJsonPath('error', true)
        ->assertJsonPath('code', 'TOO_MANY_REQUESTS')
        ->assertJsonStructure(['error', 'code', 'message']);

    expect($response->headers->get('Retry-After'))->not->toBeNull();
});

it('volta a atender o mesmo IP depois de passado o minuto', function (): void {
    foreach (range(1, 5) as $i) {
        resendFrom('203.0.113.10', "alvo{$i}@clinica.com")->assertOk();
    }

    $this->travel(61)->seconds();

    resendFrom('203.0.113.10', 'alvo6@clinica.com')->assertOk();
});

it('não deixa o teto de um e-mail alvo alcançar outro pedido do mesmo IP', function (): void {
    foreach (range(1, 3) as $_) {
        resendFrom('203.0.113.10', 'ana@clinica.com')->assertOk();
    }

    resendFrom('203.0.113.10', 'bruno@clinica.com')->assertOk();
});

it('bloqueia o quarto pedido para o mesmo e-mail ainda que venha de outro IP, sem emitir convite', function (): void {
    resendFrom('203.0.113.10', 'ana@clinica.com')->assertOk();
    resendFrom('198.51.100.7', 'ana@clinica.com')->assertOk();
    resendFrom('192.0.2.44', 'ana@clinica.com')->assertOk();

    resendFrom('203.0.113.99', 'ana@clinica.com')->assertStatus(429);

    Notification::assertSentToTimes($this->owner, ClinicOnboardingNotification::class, 3);
});

it('mantém o teto do e-mail alvo depois de virado o minuto', function (): void {
    resendFrom('203.0.113.10', 'ana@clinica.com')->assertOk();
    resendFrom('198.51.100.7', 'ana@clinica.com')->assertOk();
    resendFrom('192.0.2.44', 'ana@clinica.com')->assertOk();

    $this->travel(5)->minutes();

    resendFrom('203.0.113.99', 'ana@clinica.com')->assertStatus(429);
});

it('volta a atender o mesmo e-mail depois de passada a hora', function (): void {
    resendFrom('203.0.113.10', 'ana@clinica.com')->assertOk();
    resendFrom('198.51.100.7', 'ana@clinica.com')->assertOk();
    resendFrom('192.0.2.44', 'ana@clinica.com')->assertOk();

    $this->travel(61)->minutes();

    resendFrom('203.0.113.99', 'ana@clinica.com')->assertOk();
});
