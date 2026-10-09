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
        'document' => null,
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
        'document' => '11.222.333/0001-81',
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

beforeEach(function (): void {
    Carbon::setTestNow('2026-08-18 09:00:00');

    PassportProxyClient::configure();

    $this->clinic = stepsClinicAt(OnboardingStep::SettingPassword);
    $this->owner = stepsUserOf($this->clinic);
});

// ─── Sequência completa a partir da sessão do convite ────────────────────────

it('percorre os quatro passos com a sessão do convite, devolve o passo seguinte e grava os dados na clínica e no owner', function (): void {
    $session = $this->postJson('/api/v1/onboarding/session', ['token' => stepsInviteFor($this->owner)])
        ->assertOk()
        ->json('data');

    $token = $session['access_token'];

    expect($session['step'])->toBe(OnboardingStep::SettingPassword->value);

    $this->withToken($token)->postJson(stepsUrl('password'), stepsPasswordPayload())
        ->assertOk()
        ->assertExactJson(['data' => ['step' => OnboardingStep::ProfileSetup->value, 'completed' => false]]);

    $this->withToken($token)->postJson(stepsUrl('profile'), stepsProfilePayload())
        ->assertOk()
        ->assertExactJson(['data' => ['step' => OnboardingStep::ClinicSetup->value, 'completed' => false]]);

    $this->withToken($token)->postJson(stepsUrl('clinic'), stepsClinicPayload())
        ->assertOk()
        ->assertExactJson(['data' => ['step' => OnboardingStep::Preferences->value, 'completed' => false]]);

    $this->withToken($token)->postJson(stepsUrl('preferences'), stepsPreferencesPayload())
        ->assertOk()
        ->assertExactJson(['data' => ['step' => OnboardingStep::Completed->value, 'completed' => true]]);

    $this->withToken($token)->getJson('/api/v1/me')
        ->assertOk()
        ->assertJsonPath('data.clinic.onboarding_step', OnboardingStep::Completed->value)
        ->assertJsonPath('data.clinic.onboarding_completed', true);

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

// ─── Passo fora de ordem ─────────────────────────────────────────────────────

it('recusa com conflito o passo que não é o atual do cadastro, sem gravar nada', function (): void {
    $clinic = stepsClinicAt(OnboardingStep::SettingPassword, ['legal_name' => null]);
    Passport::actingAs(stepsUserOf($clinic));

    $this->postJson(stepsUrl('clinic'), stepsClinicPayload())
        ->assertConflict()
        ->assertJsonPath('error', true)
        ->assertJsonPath('code', 'RESOURCE_CONFLICT')
        ->assertJsonPath('conflict', 'onboarding_step')
        ->assertJsonPath('suggestions', []);

    expect($clinic->fresh()->legal_name)->toBeNull()
        ->and($clinic->fresh()->onboarding_step)->toBe(OnboardingStep::SettingPassword);
});

it('recusa qualquer passo depois do cadastro concluído', function (): void {
    $owner = stepsUserOf(stepsClinicAt(OnboardingStep::Completed, ['onboarding_completed_at' => now()]));
    Passport::actingAs($owner);

    $this->postJson(stepsUrl('preferences'), stepsPreferencesPayload())
        ->assertConflict()
        ->assertJsonPath('conflict', 'onboarding_step')
        ->assertJsonPath('message', 'O cadastro desta clínica já foi concluído.');
});

// ─── Autorização ─────────────────────────────────────────────────────────────

it('recusa o passo apresentado sem token', function (): void {
    $this->postJson(stepsUrl('password'), stepsPasswordPayload())
        ->assertUnauthorized()
        ->assertJsonPath('code', 'UNAUTHENTICATED');
});

it('recusa o passo de quem não é owner, sem avançar o cadastro', function (): void {
    $clinic = stepsClinicAt(OnboardingStep::ClinicSetup, ['legal_name' => null]);
    Passport::actingAs(stepsUserOf($clinic, 'admin'));

    $this->postJson(stepsUrl('clinic'), stepsClinicPayload())
        ->assertForbidden()
        ->assertJsonPath('code', 'FORBIDDEN');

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
    'ausente' => [[]],
]);

it('aceita a senha no limite mínimo de oito caracteres', function (): void {
    Passport::actingAs($this->owner);

    $this->postJson(stepsUrl('password'), stepsPasswordPayload([
        'password' => 'Ab3#defg',
        'password_confirmation' => 'Ab3#defg',
    ]))->assertOk();
});

// ─── Validação: perfil do owner ──────────────────────────────────────────────

it('exige nome, CPF e telefone no perfil do owner', function (): void {
    Passport::actingAs(stepsUserOf(stepsClinicAt(OnboardingStep::ProfileSetup)));

    $this->postJson(stepsUrl('profile'), [])
        ->assertUnprocessable()
        ->assertJsonPath('code', 'VALIDATION_ERROR')
        ->assertJsonStructure(['details' => ['name', 'cpf', 'phone']]);
});

it('recusa o perfil do owner com CPF inválido', function (string $cpf): void {
    Passport::actingAs(stepsUserOf(stepsClinicAt(OnboardingStep::ProfileSetup)));

    $this->postJson(stepsUrl('profile'), stepsProfilePayload(['cpf' => $cpf]))
        ->assertUnprocessable()
        ->assertJsonPath('code', 'VALIDATION_ERROR')
        ->assertJsonStructure(['details' => ['cpf']]);
})->with([
    'dígito verificador errado' => ['529.982.247-26'],
    'dígitos repetidos' => ['111.111.111-11'],
    'curto' => ['5299822'],
]);

// ─── Validação: dados da clínica ─────────────────────────────────────────────

it('exige todos os campos obrigatórios dos dados da clínica', function (): void {
    Passport::actingAs(stepsUserOf(stepsClinicAt(OnboardingStep::ClinicSetup)));

    $this->postJson(stepsUrl('clinic'), [])
        ->assertUnprocessable()
        ->assertJsonPath('code', 'VALIDATION_ERROR')
        ->assertJsonStructure(['details' => ['legal_name', 'document', 'phone', 'zip_code', 'street', 'number', 'district', 'city', 'state']])
        ->assertJsonPath('details.document', ['O campo CNPJ é obrigatório.']);
});

it('recusa os dados da clínica com campo inválido', function (array $payload, string $campo): void {
    Passport::actingAs(stepsUserOf(stepsClinicAt(OnboardingStep::ClinicSetup)));

    $this->postJson(stepsUrl('clinic'), $payload)
        ->assertUnprocessable()
        ->assertJsonPath('code', 'VALIDATION_ERROR')
        ->assertJsonStructure(['details' => [$campo]]);
})->with([
    'UF inexistente' => [fn () => stepsClinicPayload(['state' => 'XX']), 'state'],
    'CEP com letras' => [fn () => stepsClinicPayload(['zip_code' => '0131A-100']), 'zip_code'],
]);

it('aceita os dados da clínica com complemento nulo', function (): void {
    $clinic = stepsClinicAt(OnboardingStep::ClinicSetup);
    Passport::actingAs(stepsUserOf($clinic));

    $this->postJson(stepsUrl('clinic'), stepsClinicPayload(['complement' => null]))->assertOk();

    expect($clinic->fresh()->complement)->toBeNull();
});

it('aceita o CEP sem hífen e o grava apenas com os dígitos', function (): void {
    $clinic = stepsClinicAt(OnboardingStep::ClinicSetup);
    Passport::actingAs(stepsUserOf($clinic));

    $this->postJson(stepsUrl('clinic'), stepsClinicPayload(['zip_code' => '01310100']))->assertOk();

    expect($clinic->fresh()->zip_code)->toBe('01310100');
});

it('aceita a UF em minúscula e a grava em maiúscula', function (): void {
    $clinic = stepsClinicAt(OnboardingStep::ClinicSetup);
    Passport::actingAs(stepsUserOf($clinic));

    $this->postJson(stepsUrl('clinic'), stepsClinicPayload(['state' => 'sp']))->assertOk();

    expect($clinic->fresh()->state)->toBe('SP');
});

// ─── CNPJ dos dados da clínica ───────────────────────────────────────────────

it('recusa o CNPJ com dígito verificador errado', function (): void {
    $clinic = stepsClinicAt(OnboardingStep::ClinicSetup);
    Passport::actingAs(stepsUserOf($clinic));

    $this->postJson(stepsUrl('clinic'), stepsClinicPayload(['document' => '11.222.333/0001-91']))
        ->assertUnprocessable()
        ->assertJsonPath('code', 'VALIDATION_ERROR')
        ->assertJsonPath('details.document', ['Informe um CNPJ válido.']);

    expect($clinic->fresh()->document)->toBeNull();
});

it('grava o CNPJ inédito sem máscara na clínica', function (string $informado, string $gravado): void {
    $clinic = stepsClinicAt(OnboardingStep::ClinicSetup);
    Passport::actingAs(stepsUserOf($clinic));

    $this->postJson(stepsUrl('clinic'), stepsClinicPayload(['document' => $informado]))->assertOk();

    expect($clinic->fresh()->document)->toBe($gravado);
})->with([
    'numérico com máscara' => ['11.222.333/0001-81', '11222333000181'],
    'alfanumérico em minúscula com máscara' => ['12.abc.345/01de-35', '12ABC34501DE35'],
]);

it('recusa o CNPJ de outra clínica sem revelar qual clínica o detém', function (string $informado, bool $removida): void {
    $dona = stepsClinicAt(OnboardingStep::Completed, [
        'name' => 'Clínica Dona do Documento',
        'legal_name' => 'Dona do Documento Estética LTDA',
        'document' => '11222333000181',
    ]);

    if ($removida) {
        $dona->delete();
    }

    $clinic = stepsClinicAt(OnboardingStep::ClinicSetup, ['legal_name' => null]);
    Passport::actingAs(stepsUserOf($clinic));

    $response = $this->postJson(stepsUrl('clinic'), stepsClinicPayload(['document' => $informado]))
        ->assertUnprocessable()
        ->assertJsonPath('code', 'VALIDATION_ERROR')
        ->assertJsonPath('details.document', ['Este CNPJ já está cadastrado em outra clínica.']);

    expect($response->getContent())
        ->not->toContain($dona->id)
        ->not->toContain('Clínica Dona do Documento')
        ->not->toContain('Dona do Documento Estética LTDA')
        ->and($clinic->fresh()->document)->toBeNull()
        ->and($clinic->fresh()->legal_name)->toBeNull()
        ->and($clinic->fresh()->onboarding_step)->toBe(OnboardingStep::ClinicSetup);
})->with([
    'sem máscara' => ['11222333000181', false],
    'com máscara' => ['11.222.333/0001-81', false],
    'de clínica removida' => ['11.222.333/0001-81', true],
]);

it('aceita reinformar o CNPJ que a clínica já tem', function (string $informado): void {
    $clinic = stepsClinicAt(OnboardingStep::ClinicSetup, ['document' => '11222333000181']);
    Passport::actingAs(stepsUserOf($clinic));

    $this->postJson(stepsUrl('clinic'), stepsClinicPayload(['document' => $informado]))->assertOk();

    expect($clinic->fresh()->document)->toBe('11222333000181')
        ->and($clinic->fresh()->onboarding_step)->toBe(OnboardingStep::Preferences);
})->with([
    'sem máscara' => ['11222333000181'],
    'com máscara' => ['11.222.333/0001-81'],
]);

it('recusa trocar o CNPJ que a clínica já tem por outro, sem gravar nada', function (): void {
    $clinic = stepsClinicAt(OnboardingStep::ClinicSetup, ['document' => '11222333000181', 'legal_name' => null]);
    Passport::actingAs(stepsUserOf($clinic));

    $this->postJson(stepsUrl('clinic'), stepsClinicPayload(['document' => '11.444.777/0001-61']))
        ->assertUnprocessable()
        ->assertJsonPath('code', 'VALIDATION_ERROR')
        ->assertJsonPath('details.document', ['O CNPJ desta clínica já está cadastrado e não pode ser alterado aqui.']);

    expect($clinic->fresh()->document)->toBe('11222333000181')
        ->and($clinic->fresh()->legal_name)->toBeNull()
        ->and($clinic->fresh()->onboarding_step)->toBe(OnboardingStep::ClinicSetup);
});

// ─── Validação: preferências ─────────────────────────────────────────────────

it('exige fuso, abertura, fechamento e comissão nas preferências', function (): void {
    Passport::actingAs(stepsUserOf(stepsClinicAt(OnboardingStep::Preferences)));

    $this->postJson(stepsUrl('preferences'), [])
        ->assertUnprocessable()
        ->assertJsonPath('code', 'VALIDATION_ERROR')
        ->assertJsonStructure(['details' => ['timezone', 'opening_time', 'closing_time', 'uses_commission']]);
});

it('recusa as preferências com campo inválido', function (array $payload, string $campo): void {
    Passport::actingAs(stepsUserOf(stepsClinicAt(OnboardingStep::Preferences)));

    $this->postJson(stepsUrl('preferences'), $payload)
        ->assertUnprocessable()
        ->assertJsonPath('code', 'VALIDATION_ERROR')
        ->assertJsonStructure(['details' => [$campo]]);
})->with([
    'fuso inexistente' => [fn () => stepsPreferencesPayload(['timezone' => 'Marte/Olimpo']), 'timezone'],
    'abertura fora da granularidade' => [fn () => stepsPreferencesPayload(['opening_time' => '09:15']), 'opening_time'],
    'abertura em formato livre' => [fn () => stepsPreferencesPayload(['opening_time' => '9h']), 'opening_time'],
]);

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

it('descarta o convite reenviado durante o cadastro quando o último passo o conclui, e ele não abre mais sessão', function (): void {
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

    $this->postJson('/api/v1/onboarding/session', ['token' => $token])
        ->assertUnprocessable()
        ->assertJsonPath('code', 'VALIDATION_ERROR');
});

it('mantém pendente o convite emitido durante um passo que não conclui o cadastro', function (): void {
    $clinic = stepsClinicAt(OnboardingStep::ClinicSetup);
    $owner = stepsUserOf($clinic);
    $token = stepsInviteFor($owner);

    Passport::actingAs($owner);
    $this->postJson(stepsUrl('clinic'), stepsClinicPayload())->assertOk();

    expect(stepsPendingOwnerOf($token))->toBe($owner->id);
});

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
