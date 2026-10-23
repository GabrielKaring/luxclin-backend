<?php

declare(strict_types=1);

use App\Enums\ClinicRole;
use App\Enums\OnboardingStep;
use App\Models\Clinic;
use App\Models\ClinicRegistrationIntent;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Spatie\Activitylog\Models\Activity;
use Tests\Support\PassportProxyClient;

uses(RefreshDatabase::class);

const CONFIRMATION_SESSION_URL = '/api/v1/onboarding/session';

const CONFIRMATION_INTENT = [
    'clinic_name' => 'Clínica Bela Pele',
    'owner_name' => 'Maria Souza',
    'email' => 'maria.souza@clinicabelapele.app.br',
];

const CONFIRMATION_REFUSAL = ['Link inválido ou expirado. Solicite um novo convite.'];

function confirmationTokenOfNewIntent(array $attributes = []): string
{
    $token = Str::random(64);

    ClinicRegistrationIntent::factory()->create([
        ...CONFIRMATION_INTENT,
        ...$attributes,
        'token_hash' => hash('sha256', $token),
    ]);

    return $token;
}

beforeEach(function (): void {
    Carbon::setTestNow('2026-10-09 12:00:00');
    Notification::fake();
});

it('troca o link de confirmação do cadastro por uma sessão no mesmo formato do convite, no passo de definição de senha', function (): void {
    PassportProxyClient::configure();
    $token = confirmationTokenOfNewIntent();

    $data = $this->postJson(CONFIRMATION_SESSION_URL, ['token' => $token])
        ->assertOk()
        ->assertJsonStructure(['data' => ['access_token', 'refresh_token', 'token_type', 'expires_in', 'refresh_token_expires_in', 'step']])
        ->json('data');

    expect($data['step'])->toBe(OnboardingStep::SettingPassword->value)
        ->and($data['token_type'])->toBe('Bearer');
});

it('cria a clínica sem CNPJ, os papéis dela e o owner vinculado a ela com o papel owner e perfil profissional sem função, com nomes e e-mail da intenção', function (): void {
    PassportProxyClient::configure();
    $token = confirmationTokenOfNewIntent();

    $session = $this->postJson(CONFIRMATION_SESSION_URL, ['token' => $token])->assertOk()->json('data');

    $me = $this->withToken($session['access_token'])->getJson('/api/v1/me')
        ->assertOk()
        ->assertJsonPath('data.name', CONFIRMATION_INTENT['owner_name'])
        ->assertJsonPath('data.email', CONFIRMATION_INTENT['email'])
        ->assertJsonPath('data.roles', [ClinicRole::Owner->value])
        ->assertJsonPath('data.clinic.name', CONFIRMATION_INTENT['clinic_name'])
        ->assertJsonPath('data.clinic.document', null)
        ->json('data');

    $clinica = Clinic::query()->findOrFail($me['clinic_id']);
    $papeisDaClinica = DB::table('roles')->where('clinic_id', $clinica->id)->pluck('name')->sort()->values()->all();
    $papeisEsperados = collect(ClinicRole::cases())->map(fn (ClinicRole $papel): string => $papel->value)->sort()->values()->all();

    expect($papeisDaClinica)->toBe($papeisEsperados)
        ->and(User::query()->where('email', CONFIRMATION_INTENT['email'])->sole()->clinic_id)->toBe($clinica->id)
        ->and(DB::table('professional_profiles')->where('user_id', $me['id'])->get(['clinic_id', 'job_title'])->map(fn (object $row): array => (array) $row)->all())
        ->toBe([['clinic_id' => $clinica->id, 'job_title' => null]]);
});

it('inicia o teste gratuito de 14 dias contados da confirmação, não do cadastro', function (): void {
    PassportProxyClient::configure();
    $token = confirmationTokenOfNewIntent();

    $this->travelTo(Carbon::parse('2026-10-10 15:30:00'));

    $session = $this->postJson(CONFIRMATION_SESSION_URL, ['token' => $token])->assertOk()->json('data');

    $access = $this->withToken($session['access_token'])->getJson('/api/v1/me')
        ->assertOk()
        ->json('data.clinic.access');

    expect($access['status'])->toBe('trial')
        ->and(Carbon::parse($access['trial_ends_at'])->equalTo(Carbon::parse('2026-10-24 15:30:00')))->toBeTrue();
});

it('não envia e-mail de convite ao confirmar o cadastro', function (): void {
    PassportProxyClient::configure();
    $token = confirmationTokenOfNewIntent();

    $this->postJson(CONFIRMATION_SESSION_URL, ['token' => $token])->assertOk();

    Notification::assertNothingSent();
});

it('não deixa clínica nem owner gravados quando a troca da confirmação por sessão falha', function (): void {
    PassportProxyClient::configure(['password', 'refresh_token']);
    $token = confirmationTokenOfNewIntent();
    $clinicasAntes = Clinic::query()->count();
    $papeisAntes = DB::table('roles')->count();

    $this->postJson(CONFIRMATION_SESSION_URL, ['token' => $token])
        ->assertUnprocessable()
        ->assertJsonPath('details.token', ['Link inválido ou expirado. Solicite um novo convite.']);

    expect(Clinic::query()->count())->toBe($clinicasAntes)
        ->and(DB::table('roles')->count())->toBe($papeisAntes)
        ->and(User::query()->withTrashed()->where('email', CONFIRMATION_INTENT['email'])->exists())->toBeFalse();
});

it('copia para a clínica a versão, a data e o IP do aceite, apaga a intenção e deixa o IP fora do histórico da clínica', function (): void {
    PassportProxyClient::configure();
    $token = confirmationTokenOfNewIntent([
        'terms_version' => '2026-10-01',
        'terms_accepted_at' => Carbon::parse('2026-10-09 11:00:00'),
        'terms_accepted_ip' => '203.0.113.77',
    ]);

    $this->postJson(CONFIRMATION_SESSION_URL, ['token' => $token])->assertOk();

    $clinica = Clinic::query()->where('name', CONFIRMATION_INTENT['clinic_name'])->sole();
    $historico = Activity::query()->where('subject_id', $clinica->id)->get();

    expect($clinica->terms_version)->toBe('2026-10-01')
        ->and($clinica->terms_accepted_at->toDateTimeString())->toBe('2026-10-09 11:00:00')
        ->and($clinica->terms_accepted_ip)->toBe('203.0.113.77')
        ->and(ClinicRegistrationIntent::query()->count())->toBe(0)
        ->and($historico)->not->toBeEmpty()
        ->and($historico->toJson())->not->toContain('203.0.113.77');
});

it('recusa com o erro do link inválido, sem criar clínica nem owner, o link que não pode mais confirmar', function (Closure $tornaInconfirmavel): void {
    PassportProxyClient::configure();
    $token = confirmationTokenOfNewIntent();
    $tornaInconfirmavel();
    $clinicasAntes = Clinic::query()->withTrashed()->count();
    $usuariosAntes = User::query()->withTrashed()->count();

    $this->postJson(CONFIRMATION_SESSION_URL, ['token' => $token])
        ->assertUnprocessable()
        ->assertJsonPath('details.token', CONFIRMATION_REFUSAL);

    expect(Clinic::query()->withTrashed()->count())->toBe($clinicasAntes)
        ->and(User::query()->withTrashed()->count())->toBe($usuariosAntes);
})->with([
    'intenção vencida' => [fn () => test()->travelTo(ClinicRegistrationIntent::query()->sole()->expires_at->addSecond())],
    'endereço que ganhou conta depois do cadastro' => [fn () => User::factory()->create(['email' => CONFIRMATION_INTENT['email']])],
]);

it('recusa o link já confirmado quando é apresentado de novo, mantendo uma clínica só', function (): void {
    PassportProxyClient::configure();
    $token = confirmationTokenOfNewIntent();

    $this->postJson(CONFIRMATION_SESSION_URL, ['token' => $token])->assertOk();

    $this->postJson(CONFIRMATION_SESSION_URL, ['token' => $token])
        ->assertUnprocessable()
        ->assertJsonPath('details.token', CONFIRMATION_REFUSAL);

    expect(Clinic::query()->where('name', CONFIRMATION_INTENT['clinic_name'])->count())->toBe(1);
});
