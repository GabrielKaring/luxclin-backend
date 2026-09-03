<?php

declare(strict_types=1);

use App\Enums\InvitationContext;
use App\Enums\OnboardingStep;
use App\Models\Clinic;
use App\Models\User;
use App\Notifications\ClinicOnboardingNotification;
use App\Repositories\Contracts\InvitationTokenRepositoryInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Laravel\Passport\Passport;
use Spatie\Permission\PermissionRegistrar;
use Tests\Support\PassportProxyClient;

uses(RefreshDatabase::class);

const STEPS_PASSWORD = 'S3nhaF0rte#2026';

/**
 * Clínica parada num passo do cadastro, sem nenhum dado de endereço preenchido.
 *
 * @param  array<string, mixed>  $attributes
 */
function stepsClinicAt(OnboardingStep $step, array $attributes = []): Clinic
{
    return Clinic::factory()->create(array_merge([
        'onboarding_step' => $step,
        'onboarding_completed_at' => null,
    ], $attributes));
}

/**
 * @param  array<string, mixed>  $attributes
 */
function stepsUserOf(Clinic $clinic, string $role = 'owner', array $attributes = []): User
{
    app(PermissionRegistrar::class)->setPermissionsTeamId($clinic->id);

    $user = User::factory()->unverified()->create(array_merge([
        'clinic_id' => $clinic->id,
    ], $attributes));

    $user->assignRole($role);

    return $user;
}

function stepsInviteFor(User $owner): string
{
    $token = Str::random(64);

    app(InvitationTokenRepositoryInterface::class)->store(
        $owner->id,
        InvitationContext::CLINIC_ONBOARDING,
        $token,
        now()->addMinutes(InvitationContext::CLINIC_ONBOARDING->expiresInMinutes()),
    );

    return $token;
}

function stepsUrl(string $step): string
{
    return "/api/v1/onboarding/{$step}";
}

/**
 * @param  array<string, mixed>  $extra
 * @return array<string, mixed>
 */
function stepsPasswordPayload(array $extra = []): array
{
    return array_merge([
        'password' => STEPS_PASSWORD,
        'password_confirmation' => STEPS_PASSWORD,
    ], $extra);
}

/**
 * @param  array<string, mixed>  $extra
 * @return array<string, mixed>
 */
function stepsProfilePayload(array $extra = []): array
{
    return array_merge([
        'name' => 'Ana Carolina Dona',
        'cpf' => '529.982.247-25',
        'phone' => '(11) 98888-7777',
    ], $extra);
}

/**
 * @param  array<string, mixed>  $extra
 * @return array<string, mixed>
 */
function stepsClinicPayload(array $extra = []): array
{
    return array_merge([
        'legal_name' => 'Bem Estar Serviços Médicos LTDA',
        'phone' => '(11) 3344-5566',
        'zip_code' => '01310-100',
        'street' => 'Avenida Paulista',
        'number' => '1000',
        'complement' => 'Sala 42',
        'district' => 'Bela Vista',
        'city' => 'São Paulo',
        'state' => 'SP',
    ], $extra);
}

/**
 * @param  array<string, mixed>  $extra
 * @return array<string, mixed>
 */
function stepsPreferencesPayload(array $extra = []): array
{
    return array_merge([
        'timezone' => 'America/Bahia',
        'opening_time' => '09:30',
        'closing_time' => '19:00',
        'uses_commission' => true,
    ], $extra);
}

/**
 * Corpo válido do passo indicado pelo segmento da rota.
 *
 * @return array<string, mixed>
 */
function stepsPayloadFor(string $step): array
{
    return match ($step) {
        'password' => stepsPasswordPayload(),
        'profile' => stepsProfilePayload(),
        'clinic' => stepsClinicPayload(),
        'preferences' => stepsPreferencesPayload(),
    };
}

/** Passo do cadastro que cada rota atende. */
function stepsExpectedStateFor(string $step): OnboardingStep
{
    return match ($step) {
        'password' => OnboardingStep::SettingPassword,
        'profile' => OnboardingStep::ProfileSetup,
        'clinic' => OnboardingStep::ClinicSetup,
        'preferences' => OnboardingStep::Preferences,
    };
}

beforeEach(function (): void {
    Carbon::setTestNow('2026-08-18 09:00:00');

    PassportProxyClient::configure();

    $this->clinic = stepsClinicAt(OnboardingStep::SettingPassword);
    $this->owner = stepsUserOf($this->clinic);
});

// ─── Resposta de cada passo ──────────────────────────────────────────────────

it('devolve o passo seguinte, ainda incompleto, ao definir a senha', function (): void {
    Passport::actingAs($this->owner);

    $this->postJson(stepsUrl('password'), stepsPasswordPayload())
        ->assertOk()
        ->assertExactJson(['data' => ['step' => OnboardingStep::ProfileSetup->value, 'completed' => false]]);
});

it('devolve o passo seguinte, ainda incompleto, ao gravar o perfil do owner', function (): void {
    $owner = stepsUserOf(stepsClinicAt(OnboardingStep::ProfileSetup));
    Passport::actingAs($owner);

    $this->postJson(stepsUrl('profile'), stepsProfilePayload())
        ->assertOk()
        ->assertExactJson(['data' => ['step' => OnboardingStep::ClinicSetup->value, 'completed' => false]]);
});

it('devolve o passo seguinte, ainda incompleto, ao gravar os dados da clínica', function (): void {
    $owner = stepsUserOf(stepsClinicAt(OnboardingStep::ClinicSetup));
    Passport::actingAs($owner);

    $this->postJson(stepsUrl('clinic'), stepsClinicPayload())
        ->assertOk()
        ->assertExactJson(['data' => ['step' => OnboardingStep::Preferences->value, 'completed' => false]]);
});

it('conclui o cadastro no passo das preferências', function (): void {
    $owner = stepsUserOf(stepsClinicAt(OnboardingStep::Preferences));
    Passport::actingAs($owner);

    $this->postJson(stepsUrl('preferences'), stepsPreferencesPayload())
        ->assertOk()
        ->assertExactJson(['data' => ['step' => OnboardingStep::Completed->value, 'completed' => true]]);
});

// ─── Sequência completa a partir da sessão do convite ────────────────────────

it('percorre os quatro passos com a sessão obtida pelo link do convite', function (): void {
    $session = $this->postJson('/api/v1/onboarding/session', ['token' => stepsInviteFor($this->owner)])
        ->assertOk()
        ->json('data');

    $token = $session['access_token'];

    expect($session['step'])->toBe(OnboardingStep::SettingPassword->value);

    $this->withToken($token)->postJson(stepsUrl('password'), stepsPasswordPayload())
        ->assertOk()
        ->assertJsonPath('data.step', OnboardingStep::ProfileSetup->value);

    $this->withToken($token)->postJson(stepsUrl('profile'), stepsProfilePayload())
        ->assertOk()
        ->assertJsonPath('data.step', OnboardingStep::ClinicSetup->value);

    $this->withToken($token)->postJson(stepsUrl('clinic'), stepsClinicPayload())
        ->assertOk()
        ->assertJsonPath('data.step', OnboardingStep::Preferences->value);

    $this->withToken($token)->postJson(stepsUrl('preferences'), stepsPreferencesPayload())
        ->assertOk()
        ->assertJsonPath('data.step', OnboardingStep::Completed->value)
        ->assertJsonPath('data.completed', true);
});

it('reflete o cadastro concluído no perfil do usuário autenticado', function (): void {
    $session = $this->postJson('/api/v1/onboarding/session', ['token' => stepsInviteFor($this->owner)])
        ->assertOk()
        ->json('data');

    $token = $session['access_token'];

    foreach (['password', 'profile', 'clinic', 'preferences'] as $step) {
        $this->withToken($token)->postJson(stepsUrl($step), stepsPayloadFor($step))->assertOk();
    }

    $this->withToken($token)->getJson('/api/v1/me')
        ->assertOk()
        ->assertJsonPath('data.clinic.onboarding_step', OnboardingStep::Completed->value)
        ->assertJsonPath('data.clinic.onboarding_completed', true);
});

it('grava por HTTP os dados de cada passo na clínica e no owner', function (): void {
    $token = $this->postJson('/api/v1/onboarding/session', ['token' => stepsInviteFor($this->owner)])
        ->assertOk()
        ->json('data.access_token');

    foreach (['password', 'profile', 'clinic', 'preferences'] as $step) {
        $this->withToken($token)->postJson(stepsUrl($step), stepsPayloadFor($step))->assertOk();
    }

    $owner = $this->owner->fresh();
    $clinic = $this->clinic->fresh();

    expect(Hash::check(STEPS_PASSWORD, $owner->password))->toBeTrue()
        ->and($owner->name)->toBe('Ana Carolina Dona')
        ->and($owner->phone)->toBe('(11) 98888-7777')
        ->and($clinic->legal_name)->toBe('Bem Estar Serviços Médicos LTDA')
        ->and($clinic->city)->toBe('São Paulo')
        ->and($clinic->complement)->toBe('Sala 42')
        ->and($clinic->timezone)->toBe('America/Bahia')
        ->and($clinic->uses_commission)->toBeTrue()
        ->and($clinic->onboarding_completed_at)->not->toBeNull();
});

it('autoriza o passo com a sessão do convite, sem exigir login com senha', function (): void {
    $token = $this->postJson('/api/v1/onboarding/session', ['token' => stepsInviteFor($this->owner)])
        ->assertOk()
        ->json('data.access_token');

    $this->withToken($token)->postJson(stepsUrl('password'), stepsPasswordPayload())->assertOk();
});

// ─── Passo fora de ordem ─────────────────────────────────────────────────────

it('recusa com conflito o passo que não é o atual do cadastro', function (string $step): void {
    $owner = stepsUserOf(stepsClinicAt(OnboardingStep::SettingPassword));
    Passport::actingAs($owner);

    $this->postJson(stepsUrl($step), stepsPayloadFor($step))
        ->assertConflict()
        ->assertJsonPath('error', true)
        ->assertJsonPath('code', 'RESOURCE_CONFLICT')
        ->assertJsonPath('conflict', 'onboarding_step')
        ->assertJsonPath('suggestions', []);
})->with(['profile', 'clinic', 'preferences']);

it('recusa com conflito o passo já vencido', function (): void {
    $owner = stepsUserOf(stepsClinicAt(OnboardingStep::Preferences));
    Passport::actingAs($owner);

    $this->postJson(stepsUrl('password'), stepsPasswordPayload())
        ->assertConflict()
        ->assertJsonPath('conflict', 'onboarding_step');
});

it('recusa o reenvio do mesmo passo depois de concluído', function (): void {
    Passport::actingAs($this->owner);

    $this->postJson(stepsUrl('password'), stepsPasswordPayload())->assertOk();

    $this->postJson(stepsUrl('password'), stepsPasswordPayload())
        ->assertConflict()
        ->assertJsonPath('code', 'RESOURCE_CONFLICT');
});

it('recusa qualquer passo depois do cadastro concluído', function (string $step): void {
    $owner = stepsUserOf(stepsClinicAt(OnboardingStep::Completed, ['onboarding_completed_at' => now()]));
    Passport::actingAs($owner);

    $this->postJson(stepsUrl($step), stepsPayloadFor($step))
        ->assertConflict()
        ->assertJsonPath('conflict', 'onboarding_step')
        ->assertJsonPath('message', 'O cadastro desta clínica já foi concluído.');
})->with(['password', 'profile', 'clinic', 'preferences']);

it('não grava nada quando o passo submetido está fora de ordem', function (): void {
    $clinic = stepsClinicAt(OnboardingStep::SettingPassword, ['legal_name' => null]);
    Passport::actingAs(stepsUserOf($clinic));

    $this->postJson(stepsUrl('clinic'), stepsClinicPayload())->assertConflict();

    expect($clinic->fresh()->legal_name)->toBeNull()
        ->and($clinic->fresh()->onboarding_step)->toBe(OnboardingStep::SettingPassword);
});

// ─── Autorização ─────────────────────────────────────────────────────────────

it('recusa o passo apresentado sem token', function (string $step): void {
    $this->postJson(stepsUrl($step), stepsPayloadFor($step))
        ->assertUnauthorized()
        ->assertJsonPath('code', 'UNAUTHENTICATED');
})->with(['password', 'profile', 'clinic', 'preferences']);

it('recusa o passo de usuário autenticado que não é o owner', function (string $role): void {
    $user = stepsUserOf($this->clinic, $role);
    Passport::actingAs($user);

    $this->postJson(stepsUrl('password'), stepsPasswordPayload())
        ->assertForbidden()
        ->assertJsonPath('code', 'FORBIDDEN');
})->with(['admin', 'receptionist', 'professional']);

it('recusa os quatro passos para quem não é owner', function (string $step): void {
    $clinic = stepsClinicAt(stepsExpectedStateFor($step));
    Passport::actingAs(stepsUserOf($clinic, 'admin'));

    $this->postJson(stepsUrl($step), stepsPayloadFor($step))
        ->assertForbidden()
        ->assertJsonPath('code', 'FORBIDDEN');
})->with(['password', 'profile', 'clinic', 'preferences']);

it('não avança o cadastro na tentativa recusada de quem não é owner', function (): void {
    $clinic = stepsClinicAt(OnboardingStep::ClinicSetup, ['legal_name' => null]);
    Passport::actingAs(stepsUserOf($clinic, 'admin'));

    $this->postJson(stepsUrl('clinic'), stepsClinicPayload())->assertForbidden();

    expect($clinic->fresh()->onboarding_step)->toBe(OnboardingStep::ClinicSetup)
        ->and($clinic->fresh()->legal_name)->toBeNull();
});

it('recusa quem tem o papel de owner vinculado a outra clínica', function (): void {
    $outraClinica = stepsClinicAt(OnboardingStep::SettingPassword);

    app(PermissionRegistrar::class)->setPermissionsTeamId($outraClinica->id);
    $usuario = User::factory()->unverified()->create(['clinic_id' => $this->clinic->id]);
    $usuario->assignRole('owner');

    Passport::actingAs($usuario);

    $this->postJson(stepsUrl('password'), stepsPasswordPayload())
        ->assertForbidden()
        ->assertJsonPath('code', 'FORBIDDEN');
});

it('grava o passo apenas na clínica do owner autenticado', function (): void {
    $clinicaAlheia = stepsClinicAt(OnboardingStep::ClinicSetup, ['legal_name' => null]);
    stepsUserOf($clinicaAlheia);

    $clinicaDoOwner = stepsClinicAt(OnboardingStep::ClinicSetup, ['legal_name' => null]);
    Passport::actingAs(stepsUserOf($clinicaDoOwner));

    $this->postJson(stepsUrl('clinic'), stepsClinicPayload())->assertOk();

    expect($clinicaDoOwner->fresh()->legal_name)->toBe('Bem Estar Serviços Médicos LTDA')
        ->and($clinicaDoOwner->fresh()->onboarding_step)->toBe(OnboardingStep::Preferences)
        ->and($clinicaAlheia->fresh()->legal_name)->toBeNull()
        ->and($clinicaAlheia->fresh()->onboarding_step)->toBe(OnboardingStep::ClinicSetup);
});

// ─── Validação: senha ────────────────────────────────────────────────────────

it('recusa a senha inválida no primeiro passo', function (array $payload): void {
    Passport::actingAs($this->owner);

    $this->postJson(stepsUrl('password'), $payload)
        ->assertUnprocessable()
        ->assertJsonPath('code', 'VALIDATION_ERROR')
        ->assertJsonStructure(['details' => ['password']]);
})->with([
    'curta demais' => [['password' => 'S3nha#1', 'password_confirmation' => 'S3nha#1']],
    'confirmação divergente' => [['password' => STEPS_PASSWORD, 'password_confirmation' => 'Outra#Senha2026']],
    'confirmação ausente' => [['password' => STEPS_PASSWORD]],
    'ausente' => [[]],
    'vazia' => [['password' => '', 'password_confirmation' => '']],
    'não textual' => [['password' => 12345678, 'password_confirmation' => 12345678]],
]);

it('aceita a senha no limite mínimo de oito caracteres', function (): void {
    Passport::actingAs($this->owner);

    $this->postJson(stepsUrl('password'), stepsPasswordPayload([
        'password' => 'Ab3#defg',
        'password_confirmation' => 'Ab3#defg',
    ]))->assertOk();
});

it('não define a senha quando o primeiro passo é recusado na validação', function (): void {
    Passport::actingAs($this->owner);

    $this->postJson(stepsUrl('password'), ['password' => 'curta', 'password_confirmation' => 'curta'])
        ->assertUnprocessable();

    expect(Hash::check('curta', (string) $this->owner->fresh()->password))->toBeFalse()
        ->and($this->clinic->fresh()->onboarding_step)->toBe(OnboardingStep::SettingPassword);
});

// ─── Validação: perfil do owner ──────────────────────────────────────────────

it('recusa o perfil do owner com dado inválido', function (array $payload, string $campo): void {
    Passport::actingAs(stepsUserOf(stepsClinicAt(OnboardingStep::ProfileSetup)));

    $this->postJson(stepsUrl('profile'), $payload)
        ->assertUnprocessable()
        ->assertJsonPath('code', 'VALIDATION_ERROR')
        ->assertJsonStructure(['details' => [$campo]]);
})->with([
    'CPF com dígito verificador errado' => [fn () => stepsProfilePayload(['cpf' => '529.982.247-26']), 'cpf'],
    'CPF de dígitos repetidos' => [fn () => stepsProfilePayload(['cpf' => '111.111.111-11']), 'cpf'],
    'CPF curto' => [fn () => stepsProfilePayload(['cpf' => '5299822']), 'cpf'],
    'CPF ausente' => [fn () => collect(stepsProfilePayload())->except('cpf')->all(), 'cpf'],
    'nome ausente' => [fn () => collect(stepsProfilePayload())->except('name')->all(), 'name'],
    'nome vazio' => [fn () => stepsProfilePayload(['name' => '']), 'name'],
    'nome longo demais' => [fn () => stepsProfilePayload(['name' => str_repeat('a', 256)]), 'name'],
    'telefone ausente' => [fn () => collect(stepsProfilePayload())->except('phone')->all(), 'phone'],
    'telefone longo demais' => [fn () => stepsProfilePayload(['phone' => str_repeat('9', 21)]), 'phone'],
]);

it('grava o CPF do owner apenas com os dígitos', function (): void {
    $owner = stepsUserOf(stepsClinicAt(OnboardingStep::ProfileSetup));
    Passport::actingAs($owner);

    $this->postJson(stepsUrl('profile'), stepsProfilePayload(['cpf' => '529.982.247-25']))->assertOk();

    expect($owner->fresh()->cpf)->toBe('52998224725');
});

// ─── Validação: dados da clínica ─────────────────────────────────────────────

it('recusa os dados da clínica com campo inválido', function (array $payload, string $campo): void {
    Passport::actingAs(stepsUserOf(stepsClinicAt(OnboardingStep::ClinicSetup)));

    $this->postJson(stepsUrl('clinic'), $payload)
        ->assertUnprocessable()
        ->assertJsonPath('code', 'VALIDATION_ERROR')
        ->assertJsonStructure(['details' => [$campo]]);
})->with([
    'UF inexistente' => [fn () => stepsClinicPayload(['state' => 'XX']), 'state'],
    'UF com uma letra só' => [fn () => stepsClinicPayload(['state' => 'S']), 'state'],
    'UF por extenso' => [fn () => stepsClinicPayload(['state' => 'São Paulo']), 'state'],
    'CEP curto' => [fn () => stepsClinicPayload(['zip_code' => '1234']), 'zip_code'],
    'CEP com letras' => [fn () => stepsClinicPayload(['zip_code' => '0131A-100']), 'zip_code'],
    'CEP longo demais' => [fn () => stepsClinicPayload(['zip_code' => '013101000']), 'zip_code'],
    'razão social ausente' => [fn () => collect(stepsClinicPayload())->except('legal_name')->all(), 'legal_name'],
    'telefone ausente' => [fn () => collect(stepsClinicPayload())->except('phone')->all(), 'phone'],
    'logradouro ausente' => [fn () => collect(stepsClinicPayload())->except('street')->all(), 'street'],
    'número ausente' => [fn () => collect(stepsClinicPayload())->except('number')->all(), 'number'],
    'bairro ausente' => [fn () => collect(stepsClinicPayload())->except('district')->all(), 'district'],
    'cidade ausente' => [fn () => collect(stepsClinicPayload())->except('city')->all(), 'city'],
    'UF ausente' => [fn () => collect(stepsClinicPayload())->except('state')->all(), 'state'],
    'corpo vazio' => [fn () => [], 'legal_name'],
]);

it('aceita os dados da clínica sem complemento', function (mixed $complemento): void {
    $clinic = stepsClinicAt(OnboardingStep::ClinicSetup);
    Passport::actingAs(stepsUserOf($clinic));

    $this->postJson(stepsUrl('clinic'), collect(stepsClinicPayload(['complement' => $complemento]))
        ->reject(fn ($valor): bool => $valor === 'ausente')
        ->all())->assertOk();

    expect($clinic->fresh()->complement)->toBeNull();
})->with([
    'nulo' => [null],
    'omitido' => ['ausente'],
]);

it('grava o CEP apenas com os dígitos', function (string $informado): void {
    $clinic = stepsClinicAt(OnboardingStep::ClinicSetup);
    Passport::actingAs(stepsUserOf($clinic));

    $this->postJson(stepsUrl('clinic'), stepsClinicPayload(['zip_code' => $informado]))->assertOk();

    expect($clinic->fresh()->zip_code)->toBe('01310100');
})->with([
    'com hífen' => ['01310-100'],
    'sem hífen' => ['01310100'],
]);

it('aceita a UF em minúscula e a grava em maiúscula', function (): void {
    $clinic = stepsClinicAt(OnboardingStep::ClinicSetup);
    Passport::actingAs(stepsUserOf($clinic));

    $this->postJson(stepsUrl('clinic'), stepsClinicPayload(['state' => 'sp']))->assertOk();

    expect($clinic->fresh()->state)->toBe('SP');
});

it('não altera o documento da clínica quando o corpo traz um CNPJ', function (): void {
    $clinic = stepsClinicAt(OnboardingStep::ClinicSetup, ['document' => '11222333000181']);
    Passport::actingAs(stepsUserOf($clinic));

    $this->postJson(stepsUrl('clinic'), stepsClinicPayload(['document' => '99888777000166']))->assertOk();

    expect($clinic->fresh()->document)->toBe('11222333000181');
});

it('não grava dado nenhum da clínica quando o passo é recusado na validação', function (): void {
    $clinic = stepsClinicAt(OnboardingStep::ClinicSetup, ['legal_name' => null]);
    Passport::actingAs(stepsUserOf($clinic));

    $this->postJson(stepsUrl('clinic'), stepsClinicPayload(['state' => 'XX']))->assertUnprocessable();

    expect($clinic->fresh()->legal_name)->toBeNull()
        ->and($clinic->fresh()->onboarding_step)->toBe(OnboardingStep::ClinicSetup);
});

// ─── Validação: preferências ─────────────────────────────────────────────────

it('recusa as preferências com campo inválido', function (array $payload, string $campo): void {
    Passport::actingAs(stepsUserOf(stepsClinicAt(OnboardingStep::Preferences)));

    $this->postJson(stepsUrl('preferences'), $payload)
        ->assertUnprocessable()
        ->assertJsonPath('code', 'VALIDATION_ERROR')
        ->assertJsonStructure(['details' => [$campo]]);
})->with([
    'fuso inexistente' => [fn () => stepsPreferencesPayload(['timezone' => 'Marte/Olimpo']), 'timezone'],
    'fuso ausente' => [fn () => collect(stepsPreferencesPayload())->except('timezone')->all(), 'timezone'],
    'abertura fora da granularidade' => [fn () => stepsPreferencesPayload(['opening_time' => '09:15']), 'opening_time'],
    'fechamento fora da granularidade' => [fn () => stepsPreferencesPayload(['closing_time' => '19:45']), 'closing_time'],
    'abertura em formato livre' => [fn () => stepsPreferencesPayload(['opening_time' => '9h']), 'opening_time'],
    'abertura com segundos' => [fn () => stepsPreferencesPayload(['opening_time' => '09:30:00']), 'opening_time'],
    'hora inexistente' => [fn () => stepsPreferencesPayload(['opening_time' => '24:00']), 'opening_time'],
    'abertura ausente' => [fn () => collect(stepsPreferencesPayload())->except('opening_time')->all(), 'opening_time'],
    'fechamento ausente' => [fn () => collect(stepsPreferencesPayload())->except('closing_time')->all(), 'closing_time'],
    'comissão ausente' => [fn () => collect(stepsPreferencesPayload())->except('uses_commission')->all(), 'uses_commission'],
    'comissão não booleana' => [fn () => stepsPreferencesPayload(['uses_commission' => 'talvez']), 'uses_commission'],
]);

it('recusa o fechamento anterior à abertura', function (): void {
    Passport::actingAs(stepsUserOf(stepsClinicAt(OnboardingStep::Preferences)));

    $this->postJson(stepsUrl('preferences'), stepsPreferencesPayload([
        'opening_time' => '18:00',
        'closing_time' => '09:00',
    ]))
        ->assertUnprocessable()
        ->assertJsonStructure(['details' => ['closing_time']]);
});

it('recusa o fechamento no mesmo horário da abertura', function (): void {
    Passport::actingAs(stepsUserOf(stepsClinicAt(OnboardingStep::Preferences)));

    $this->postJson(stepsUrl('preferences'), stepsPreferencesPayload([
        'opening_time' => '08:00',
        'closing_time' => '08:00',
    ]))
        ->assertUnprocessable()
        ->assertJsonStructure(['details' => ['closing_time']]);
});

it('aceita a janela mínima de meia hora', function (): void {
    $clinic = stepsClinicAt(OnboardingStep::Preferences);
    Passport::actingAs(stepsUserOf($clinic));

    $this->postJson(stepsUrl('preferences'), stepsPreferencesPayload([
        'opening_time' => '08:00',
        'closing_time' => '08:30',
    ]))->assertOk();

    expect($clinic->fresh()->closing_time)->toStartWith('08:30');
});

it('conclui o cadastro da clínica que não remunera por comissão', function (): void {
    $clinic = stepsClinicAt(OnboardingStep::Preferences, ['uses_commission' => true]);
    Passport::actingAs(stepsUserOf($clinic));

    $this->postJson(stepsUrl('preferences'), stepsPreferencesPayload(['uses_commission' => false]))
        ->assertOk()
        ->assertJsonPath('data.completed', true);

    expect($clinic->fresh()->uses_commission)->toBeFalse();
});

it('não conclui o cadastro quando as preferências são recusadas na validação', function (): void {
    $clinic = stepsClinicAt(OnboardingStep::Preferences);
    Passport::actingAs(stepsUserOf($clinic));

    $this->postJson(stepsUrl('preferences'), stepsPreferencesPayload(['timezone' => 'Marte/Olimpo']))
        ->assertUnprocessable();

    expect($clinic->fresh()->onboarding_step)->toBe(OnboardingStep::Preferences)
        ->and($clinic->fresh()->onboarding_completed_at)->toBeNull();
});

// ─── Convite pendente ao fim do cadastro ─────────────────────────────────────

/** Token em claro do último convite notificado ao owner; o banco só guarda o hash. */
function stepsNotifiedToken(User $owner): string
{
    $tokens = [];

    Notification::assertSentTo(
        $owner,
        ClinicOnboardingNotification::class,
        function (ClinicOnboardingNotification $notification) use (&$tokens): bool {
            parse_str((string) parse_url((string) $notification->toMail()->actionUrl, PHP_URL_QUERY), $query);
            $tokens[] = $query['token'];

            return true;
        },
    );

    return (string) end($tokens);
}

function stepsPendingOwnerOf(string $token): ?string
{
    return app(InvitationTokenRepositoryInterface::class)
        ->findPendingUserId($token, InvitationContext::CLINIC_ONBOARDING);
}

it('descarta o convite reenviado durante o cadastro quando o último passo o conclui', function (): void {
    Notification::fake();

    $clinic = stepsClinicAt(OnboardingStep::Preferences);
    $owner = stepsUserOf($clinic, 'owner', ['email' => 'dona@clinica.com']);

    $this->postJson('/api/v1/onboarding/resend', ['email' => 'dona@clinica.com'])->assertOk();
    $token = stepsNotifiedToken($owner);

    expect(stepsPendingOwnerOf($token))->toBe($owner->id);

    Passport::actingAs($owner);
    $this->postJson(stepsUrl('preferences'), stepsPreferencesPayload())
        ->assertOk()
        ->assertJsonPath('data.completed', true);

    expect(stepsPendingOwnerOf($token))->toBeNull();
});

it('não abre mais sessão com o convite descartado pela conclusão do cadastro', function (): void {
    Notification::fake();

    $clinic = stepsClinicAt(OnboardingStep::Preferences);
    $owner = stepsUserOf($clinic, 'owner', ['email' => 'dona@clinica.com']);

    $this->postJson('/api/v1/onboarding/resend', ['email' => 'dona@clinica.com'])->assertOk();
    $token = stepsNotifiedToken($owner);

    Passport::actingAs($owner);
    $this->postJson(stepsUrl('preferences'), stepsPreferencesPayload())->assertOk();

    $this->postJson('/api/v1/onboarding/session', ['token' => $token])
        ->assertUnprocessable()
        ->assertJsonPath('code', 'VALIDATION_ERROR');
});

it('mantém pendente o convite emitido durante um passo que não conclui o cadastro', function (string $step): void {
    $clinic = stepsClinicAt(stepsExpectedStateFor($step));
    $owner = stepsUserOf($clinic);
    $token = stepsInviteFor($owner);

    Passport::actingAs($owner);
    $this->postJson(stepsUrl($step), stepsPayloadFor($step))->assertOk();

    expect(stepsPendingOwnerOf($token))->toBe($owner->id);
})->with(['password', 'profile', 'clinic']);

it('não descarta o convite pendente do owner de outra clínica ao concluir o cadastro', function (): void {
    $outraClinica = stepsClinicAt(OnboardingStep::SettingPassword);
    $outroOwner = stepsUserOf($outraClinica);
    $tokenAlheio = stepsInviteFor($outroOwner);

    $clinic = stepsClinicAt(OnboardingStep::Preferences);
    $owner = stepsUserOf($clinic);

    Passport::actingAs($owner);
    $this->postJson(stepsUrl('preferences'), stepsPreferencesPayload())->assertOk();

    expect(stepsPendingOwnerOf($tokenAlheio))->toBe($outroOwner->id);
});
