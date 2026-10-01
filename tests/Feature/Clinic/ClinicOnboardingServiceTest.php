<?php

declare(strict_types=1);

use App\Enums\InvitationContext;
use App\Enums\OnboardingStep;
use App\Enums\ResourceConflictKind;
use App\Enums\Weekday;
use App\Exceptions\ClinicOnboardingException;
use App\Exceptions\ResourceConflictException;
use App\Models\Clinic;
use App\Models\ClinicBusinessHour;
use App\Models\User;
use App\Repositories\Contracts\ClinicBusinessHourRepositoryInterface;
use App\Repositories\Contracts\ClinicRepositoryInterface;
use App\Repositories\Contracts\InvitationTokenRepositoryInterface;
use App\Services\Clinic\ClinicOnboardingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Mockery\MockInterface;
use Spatie\Permission\PermissionRegistrar;

uses(RefreshDatabase::class);

const ONBOARDING_PASSWORD = 'S3nhaF0rte#2026';

function onboardingService(): ClinicOnboardingService
{
    return app(ClinicOnboardingService::class);
}

/**
 * @param  array<string, mixed>  $attributes
 */
function onboardingClinicAt(OnboardingStep $step, array $attributes = []): Clinic
{
    return Clinic::factory()->create(array_merge([
        'onboarding_step' => $step,
        'onboarding_completed_at' => null,
    ], $attributes));
}

/**
 * @param  array<string, mixed>  $attributes
 */
function onboardingOwnerFor(Clinic $clinic, array $attributes = []): User
{
    app(PermissionRegistrar::class)->setPermissionsTeamId($clinic->id);

    $owner = User::factory()->unverified()->create(array_merge([
        'clinic_id' => $clinic->id,
    ], $attributes));

    $owner->assignRole('owner');

    return $owner;
}

/**
 * @return array<string, string>
 */
function onboardingProfileData(array $extra = []): array
{
    return array_merge([
        'name' => 'Ana Carolina Dona',
        'cpf' => '529.982.247-25',
        'phone' => '(11) 98888-7777',
    ], $extra);
}

/**
 * @return array<string, string|null>
 */
function onboardingClinicData(array $extra = []): array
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
 * @return array<string, string|bool>
 */
function onboardingPreferencesData(array $extra = []): array
{
    return array_merge([
        'timezone' => 'America/Bahia',
        'opening_time' => '09:30',
        'closing_time' => '19:45',
        'uses_commission' => true,
    ], $extra);
}

function submitOnboardingStep(string $step, User $owner): Clinic
{
    $service = onboardingService();

    return match ($step) {
        'senha' => $service->setPassword($owner, ONBOARDING_PASSWORD),
        'perfil' => $service->setProfile($owner, onboardingProfileData()),
        'clinica' => $service->setClinicData($owner, onboardingClinicData()),
        'preferencias' => $service->setPreferences($owner, onboardingPreferencesData()),
    };
}

function onboardingRawUserColumn(User $owner, string $column): mixed
{
    return DB::table('users')->where('id', $owner->id)->value($column);
}

function onboardingRawClinicColumn(Clinic $clinic, string $column): mixed
{
    return DB::table('clinics')->where('id', $clinic->id)->value($column);
}

function onboardingBusinessHours(Clinic $clinic): Collection
{
    return ClinicBusinessHour::query()
        ->where('clinic_id', $clinic->id)
        ->orderBy('weekday')
        ->get();
}

function onboardingInviteFor(User $owner): string
{
    $token = Str::random(64);
    $context = InvitationContext::CLINIC_ONBOARDING;

    app(InvitationTokenRepositoryInterface::class)
        ->store($owner->id, $context, $token, now()->addMinutes($context->expiresInMinutes()));

    return $token;
}

function onboardingPendingOwnerOf(string $token): ?string
{
    return app(InvitationTokenRepositoryInterface::class)
        ->findPendingUserId($token, InvitationContext::CLINIC_ONBOARDING);
}

describe('Passo da senha', function (): void {
    it('avança o cadastro para o passo do perfil', function (): void {
        $clinic = onboardingClinicAt(OnboardingStep::SettingPassword);
        $owner = onboardingOwnerFor($clinic);

        $updated = onboardingService()->setPassword($owner, ONBOARDING_PASSWORD);

        expect($updated->onboarding_step)->toBe(OnboardingStep::ProfileSetup);
    });

    it('persiste o passo seguinte na clínica, e não só no retorno', function (): void {
        $clinic = onboardingClinicAt(OnboardingStep::SettingPassword);
        $owner = onboardingOwnerFor($clinic);

        onboardingService()->setPassword($owner, ONBOARDING_PASSWORD);

        expect($clinic->fresh()->onboarding_step)->toBe(OnboardingStep::ProfileSetup);
    });

    it('grava a senha do owner hasheada, nunca em texto claro', function (): void {
        $clinic = onboardingClinicAt(OnboardingStep::SettingPassword);
        $owner = onboardingOwnerFor($clinic);

        onboardingService()->setPassword($owner, ONBOARDING_PASSWORD);

        expect(onboardingRawUserColumn($owner, 'password'))->not->toBe(ONBOARDING_PASSWORD);
    });

    it('grava uma senha que autentica o owner com o texto informado', function (): void {
        $clinic = onboardingClinicAt(OnboardingStep::SettingPassword);
        $owner = onboardingOwnerFor($clinic);

        onboardingService()->setPassword($owner, ONBOARDING_PASSWORD);

        expect(Hash::check(ONBOARDING_PASSWORD, (string) onboardingRawUserColumn($owner, 'password')))->toBeTrue();
    });

    it('marca o e-mail do owner como verificado', function (): void {
        Carbon::setTestNow('2026-08-18 10:15:00');

        $clinic = onboardingClinicAt(OnboardingStep::SettingPassword);
        $owner = onboardingOwnerFor($clinic);

        onboardingService()->setPassword($owner, ONBOARDING_PASSWORD);

        expect($owner->fresh()->email_verified_at?->toDateTimeString())->toBe('2026-08-18 10:15:00');
    });

    it('não preenche o perfil do owner no passo da senha', function (): void {
        $clinic = onboardingClinicAt(OnboardingStep::SettingPassword);
        $owner = onboardingOwnerFor($clinic, ['name' => 'Convidada', 'cpf' => null, 'phone' => null]);

        onboardingService()->setPassword($owner, ONBOARDING_PASSWORD);

        expect($owner->fresh()->only(['name', 'cpf', 'phone']))
            ->toBe(['name' => 'Convidada', 'cpf' => null, 'phone' => null]);
    });

    it('não conclui o cadastro no primeiro passo', function (): void {
        $clinic = onboardingClinicAt(OnboardingStep::SettingPassword);
        $owner = onboardingOwnerFor($clinic);

        onboardingService()->setPassword($owner, ONBOARDING_PASSWORD);

        expect($clinic->fresh()->onboarding_completed_at)->toBeNull();
    });
});

describe('Passo do perfil', function (): void {
    it('avança o cadastro para o passo dos dados da clínica', function (): void {
        $clinic = onboardingClinicAt(OnboardingStep::ProfileSetup);
        $owner = onboardingOwnerFor($clinic);

        $updated = onboardingService()->setProfile($owner, onboardingProfileData());

        expect($updated->onboarding_step)->toBe(OnboardingStep::ClinicSetup);
    });

    it('grava nome e telefone do owner', function (): void {
        $clinic = onboardingClinicAt(OnboardingStep::ProfileSetup);
        $owner = onboardingOwnerFor($clinic);

        onboardingService()->setProfile($owner, onboardingProfileData());

        expect($owner->fresh()->only(['name', 'phone']))
            ->toBe(['name' => 'Ana Carolina Dona', 'phone' => '(11) 98888-7777']);
    });

    it('normaliza o CPF mascarado para apenas dígitos', function (): void {
        $clinic = onboardingClinicAt(OnboardingStep::ProfileSetup);
        $owner = onboardingOwnerFor($clinic);

        onboardingService()->setProfile($owner, onboardingProfileData(['cpf' => '529.982.247-25']));

        expect($owner->fresh()->cpf)->toBe('52998224725');
    });

    it('mantém o CPF que já chega apenas com dígitos', function (): void {
        $clinic = onboardingClinicAt(OnboardingStep::ProfileSetup);
        $owner = onboardingOwnerFor($clinic);

        onboardingService()->setProfile($owner, onboardingProfileData(['cpf' => '52998224725']));

        expect($owner->fresh()->cpf)->toBe('52998224725');
    });

    it('não altera a senha já definida pelo owner', function (): void {
        $clinic = onboardingClinicAt(OnboardingStep::ProfileSetup);
        $owner = onboardingOwnerFor($clinic, ['password' => ONBOARDING_PASSWORD]);
        $hashBefore = onboardingRawUserColumn($owner, 'password');

        onboardingService()->setProfile($owner, onboardingProfileData());

        expect(onboardingRawUserColumn($owner, 'password'))->toBe($hashBefore);
    });

    it('não preenche o endereço da clínica no passo do perfil', function (): void {
        $clinic = onboardingClinicAt(OnboardingStep::ProfileSetup);
        $owner = onboardingOwnerFor($clinic);

        onboardingService()->setProfile($owner, onboardingProfileData());

        expect($clinic->fresh()->only(['legal_name', 'street', 'city']))
            ->toBe(['legal_name' => null, 'street' => null, 'city' => null]);
    });
});

describe('Passo dos dados da clínica', function (): void {
    it('avança o cadastro para o passo das preferências', function (): void {
        $clinic = onboardingClinicAt(OnboardingStep::ClinicSetup);
        $owner = onboardingOwnerFor($clinic);

        $updated = onboardingService()->setClinicData($owner, onboardingClinicData());

        expect($updated->onboarding_step)->toBe(OnboardingStep::Preferences);
    });

    it('grava razão social, telefone e endereço estruturado', function (): void {
        $clinic = onboardingClinicAt(OnboardingStep::ClinicSetup);
        $owner = onboardingOwnerFor($clinic);

        onboardingService()->setClinicData($owner, onboardingClinicData());

        expect($clinic->fresh()->only([
            'legal_name', 'phone', 'zip_code', 'street', 'number', 'complement', 'district', 'city', 'state',
        ]))->toBe([
            'legal_name' => 'Bem Estar Serviços Médicos LTDA',
            'phone' => '(11) 3344-5566',
            'zip_code' => '01310100',
            'street' => 'Avenida Paulista',
            'number' => '1000',
            'complement' => 'Sala 42',
            'district' => 'Bela Vista',
            'city' => 'São Paulo',
            'state' => 'SP',
        ]);
    });

    it('aceita endereço sem complemento, gravando nulo', function (): void {
        $clinic = onboardingClinicAt(OnboardingStep::ClinicSetup);
        $owner = onboardingOwnerFor($clinic);
        $data = onboardingClinicData();
        unset($data['complement']);

        onboardingService()->setClinicData($owner, $data);

        expect($clinic->fresh()->complement)->toBeNull();
    });

    it('preserva o nome fantasia e o CNPJ definidos no provisionamento', function (): void {
        $clinic = onboardingClinicAt(OnboardingStep::ClinicSetup, [
            'name' => 'Clínica Bem Estar',
            'document' => '11222333000181',
        ]);
        $owner = onboardingOwnerFor($clinic);

        onboardingService()->setClinicData($owner, onboardingClinicData());

        expect($clinic->fresh()->only(['name', 'document']))
            ->toBe(['name' => 'Clínica Bem Estar', 'document' => '11222333000181']);
    });

    it('não mexe na janela de funcionamento no passo dos dados da clínica', function (): void {
        $clinic = onboardingClinicAt(OnboardingStep::ClinicSetup);
        $owner = onboardingOwnerFor($clinic);

        onboardingService()->setClinicData($owner, onboardingClinicData());

        expect($clinic->fresh()->only(['opening_time', 'closing_time']))
            ->toBe(['opening_time' => '08:00:00', 'closing_time' => '18:00:00']);
    });
});

describe('Passo das preferências', function (): void {
    it('conclui o cadastro da clínica', function (): void {
        $clinic = onboardingClinicAt(OnboardingStep::Preferences);
        $owner = onboardingOwnerFor($clinic);

        $updated = onboardingService()->setPreferences($owner, onboardingPreferencesData());

        expect($updated->onboarding_step)->toBe(OnboardingStep::Completed);
    });

    it('carimba o instante da conclusão do cadastro', function (): void {
        Carbon::setTestNow('2026-08-31 23:50:00');

        $clinic = onboardingClinicAt(OnboardingStep::Preferences);
        $owner = onboardingOwnerFor($clinic);

        onboardingService()->setPreferences($owner, onboardingPreferencesData());

        expect($clinic->fresh()->onboarding_completed_at?->toDateTimeString())->toBe('2026-08-31 23:50:00');
    });

    it('grava fuso, janela de funcionamento e uso de comissão na clínica', function (): void {
        $clinic = onboardingClinicAt(OnboardingStep::Preferences, ['uses_commission' => false]);
        $owner = onboardingOwnerFor($clinic);

        onboardingService()->setPreferences($owner, onboardingPreferencesData());

        expect($clinic->fresh()->only(['timezone', 'opening_time', 'closing_time', 'uses_commission']))
            ->toBe([
                'timezone' => 'America/Bahia',
                'opening_time' => '09:30:00',
                'closing_time' => '19:45:00',
                'uses_commission' => true,
            ]);
    });

    it('aceita desligar a comissão nas preferências', function (): void {
        $clinic = onboardingClinicAt(OnboardingStep::Preferences, ['uses_commission' => true]);
        $owner = onboardingOwnerFor($clinic);

        onboardingService()->setPreferences($owner, onboardingPreferencesData(['uses_commission' => false]));

        expect($clinic->fresh()->uses_commission)->toBeFalse();
    });

    it('propaga a janela informada para todos os dias atendidos da grade semanal', function (): void {
        $clinic = onboardingClinicAt(OnboardingStep::Preferences);
        $owner = onboardingOwnerFor($clinic);

        onboardingService()->setPreferences($owner, onboardingPreferencesData());

        $openDays = onboardingBusinessHours($clinic)->where('is_open', true);

        expect($openDays)->toHaveCount(7)
            ->and($openDays->pluck('opening_time')->unique()->all())->toBe(['09:30:00'])
            ->and($openDays->pluck('closing_time')->unique()->all())->toBe(['19:45:00']);
    });

    it('mantém sem janela o dia em que a clínica não atende', function (): void {
        $clinic = onboardingClinicAt(OnboardingStep::Preferences);
        $owner = onboardingOwnerFor($clinic);

        ClinicBusinessHour::query()
            ->where('clinic_id', $clinic->id)
            ->where('weekday', Weekday::Sunday->value)
            ->update(['is_open' => false, 'opening_time' => null, 'closing_time' => null]);

        onboardingService()->setPreferences($owner, onboardingPreferencesData());

        $sunday = onboardingBusinessHours($clinic)->firstWhere('weekday', Weekday::Sunday);

        expect($sunday->is_open)->toBeFalse()
            ->and($sunday->opening_time)->toBeNull()
            ->and($sunday->closing_time)->toBeNull();
    });

    it('deixa a clínica declarando na grade o mesmo horário que declara no cadastro', function (): void {
        $clinic = onboardingClinicAt(OnboardingStep::Preferences);
        $owner = onboardingOwnerFor($clinic);

        $updated = onboardingService()->setPreferences($owner, onboardingPreferencesData([
            'opening_time' => '07:15',
            'closing_time' => '21:00',
        ]));

        $monday = onboardingBusinessHours($clinic)->firstWhere('weekday', Weekday::Monday);

        expect($monday->opening_time)->toBe($updated->opening_time)
            ->and($monday->closing_time)->toBe($updated->closing_time);
    });

    it('não altera os dados do owner no passo das preferências', function (): void {
        $clinic = onboardingClinicAt(OnboardingStep::Preferences);
        $owner = onboardingOwnerFor($clinic, ['name' => 'Ana Carolina Dona', 'cpf' => '52998224725']);

        onboardingService()->setPreferences($owner, onboardingPreferencesData());

        expect($owner->fresh()->only(['name', 'cpf']))
            ->toBe(['name' => 'Ana Carolina Dona', 'cpf' => '52998224725']);
    });
});

describe('Sequência completa do cadastro', function (): void {
    it('leva a clínica de setting_password até completed passo a passo', function (): void {
        $clinic = onboardingClinicAt(OnboardingStep::SettingPassword);
        $owner = onboardingOwnerFor($clinic);
        $service = onboardingService();

        $steps = [
            fn (): Clinic => $service->setPassword($owner, ONBOARDING_PASSWORD),
            fn (): Clinic => $service->setProfile($owner, onboardingProfileData()),
            fn (): Clinic => $service->setClinicData($owner, onboardingClinicData()),
            fn (): Clinic => $service->setPreferences($owner, onboardingPreferencesData()),
        ];

        $reached = array_map(fn (Closure $step): OnboardingStep => $step()->onboarding_step, $steps);

        expect($reached)->toBe([
            OnboardingStep::ProfileSetup,
            OnboardingStep::ClinicSetup,
            OnboardingStep::Preferences,
            OnboardingStep::Completed,
        ]);
    });

    it('preserva o que cada passo gravou até o fim do cadastro', function (): void {
        $clinic = onboardingClinicAt(OnboardingStep::SettingPassword);
        $owner = onboardingOwnerFor($clinic);
        $service = onboardingService();

        $service->setPassword($owner, ONBOARDING_PASSWORD);
        $service->setProfile($owner, onboardingProfileData());
        $service->setClinicData($owner, onboardingClinicData());
        $service->setPreferences($owner, onboardingPreferencesData());

        $owner = $owner->fresh();

        expect(Hash::check(ONBOARDING_PASSWORD, (string) $owner->password))->toBeTrue()
            ->and($owner->email_verified_at)->not->toBeNull()
            ->and($owner->cpf)->toBe('52998224725')
            ->and($clinic->fresh()->legal_name)->toBe('Bem Estar Serviços Médicos LTDA')
            ->and($clinic->fresh()->timezone)->toBe('America/Bahia');
    });

    it('grava o passo concluído como string na coluna', function (): void {
        $clinic = onboardingClinicAt(OnboardingStep::Preferences);
        $owner = onboardingOwnerFor($clinic);

        onboardingService()->setPreferences($owner, onboardingPreferencesData());

        expect(onboardingRawClinicColumn($clinic, 'onboarding_step'))->toBe('completed');
    });
});

describe('Recusa de passo fora de ordem', function (): void {
    it('recusa o passo que não é o atual do cadastro', function (OnboardingStep $current, string $submitted): void {
        $clinic = onboardingClinicAt($current);
        $owner = onboardingOwnerFor($clinic);

        expect(fn (): Clinic => submitOnboardingStep($submitted, $owner))
            ->toThrow(ClinicOnboardingException::class);
    })->with([
        'pula o perfil e envia os dados da clínica' => [OnboardingStep::ProfileSetup, 'clinica'],
        'pula dois passos e envia as preferências' => [OnboardingStep::ProfileSetup, 'preferencias'],
        'volta e reenvia a senha já definida' => [OnboardingStep::ClinicSetup, 'senha'],
        'volta e reenvia o perfil já preenchido' => [OnboardingStep::Preferences, 'perfil'],
        'envia a senha antes de abrir o link do convite' => [OnboardingStep::Registered, 'senha'],
        'reenvia as preferências de cadastro concluído' => [OnboardingStep::Completed, 'preferencias'],
        'reenvia os dados de clínica de cadastro concluído' => [OnboardingStep::Completed, 'clinica'],
    ]);

    it('sinaliza o passo do cadastro como recurso em conflito', function (): void {
        $clinic = onboardingClinicAt(OnboardingStep::ProfileSetup);
        $owner = onboardingOwnerFor($clinic);

        try {
            onboardingService()->setClinicData($owner, onboardingClinicData());
            $this->fail('Esperava a recusa do passo fora de ordem.');
        } catch (ClinicOnboardingException $e) {
            expect($e->conflict)->toBe(ResourceConflictKind::OnboardingStep);
        }
    });

    it('trata a recusa como conflito de recurso, e não como erro de validação', function (): void {
        $clinic = onboardingClinicAt(OnboardingStep::ProfileSetup);
        $owner = onboardingOwnerFor($clinic);

        expect(fn (): Clinic => onboardingService()->setClinicData($owner, onboardingClinicData()))
            ->toThrow(ResourceConflictException::class);
    });

    it('não avança o passo do cadastro quando recusa a submissão', function (): void {
        $clinic = onboardingClinicAt(OnboardingStep::ProfileSetup);
        $owner = onboardingOwnerFor($clinic);

        try {
            onboardingService()->setClinicData($owner, onboardingClinicData());
        } catch (ClinicOnboardingException) {
            // O estado gravado é o que interessa aqui.
        }

        expect($clinic->fresh()->onboarding_step)->toBe(OnboardingStep::ProfileSetup);
    });

    it('não grava o dado do passo pulado', function (): void {
        $clinic = onboardingClinicAt(OnboardingStep::ProfileSetup);
        $owner = onboardingOwnerFor($clinic);

        try {
            onboardingService()->setClinicData($owner, onboardingClinicData());
        } catch (ClinicOnboardingException) {
            // O estado gravado é o que interessa aqui.
        }

        expect($clinic->fresh()->legal_name)->toBeNull();
    });

    it('não sobrescreve o perfil já preenchido quando o passo é reenviado', function (): void {
        $clinic = onboardingClinicAt(OnboardingStep::Preferences);
        $owner = onboardingOwnerFor($clinic, [
            'name' => 'Ana Carolina Dona',
            'cpf' => '52998224725',
            'phone' => '(11) 98888-7777',
        ]);

        try {
            onboardingService()->setProfile($owner, onboardingProfileData([
                'name' => 'Outra Pessoa',
                'cpf' => '390.533.447-05',
                'phone' => '(11) 90000-0000',
            ]));
        } catch (ClinicOnboardingException) {
            // O estado gravado é o que interessa aqui.
        }

        expect($owner->fresh()->only(['name', 'cpf', 'phone']))->toBe([
            'name' => 'Ana Carolina Dona',
            'cpf' => '52998224725',
            'phone' => '(11) 98888-7777',
        ]);
    });

    it('não sobrescreve a senha já definida quando o passo da senha é reenviado', function (): void {
        $clinic = onboardingClinicAt(OnboardingStep::ClinicSetup);
        $owner = onboardingOwnerFor($clinic, ['password' => 'SenhaAntiga#2026']);

        try {
            onboardingService()->setPassword($owner, ONBOARDING_PASSWORD);
        } catch (ClinicOnboardingException) {
            // O estado gravado é o que interessa aqui.
        }

        expect(Hash::check('SenhaAntiga#2026', (string) onboardingRawUserColumn($owner, 'password')))->toBeTrue();
    });

    it('preserva a data de conclusão de cadastro já concluído', function (): void {
        $clinic = onboardingClinicAt(OnboardingStep::Completed, [
            'onboarding_completed_at' => '2026-01-10 08:00:00',
        ]);
        $owner = onboardingOwnerFor($clinic);

        try {
            onboardingService()->setPreferences($owner, onboardingPreferencesData());
        } catch (ClinicOnboardingException) {
            // O estado gravado é o que interessa aqui.
        }

        expect($clinic->fresh()->onboarding_completed_at?->toDateTimeString())->toBe('2026-01-10 08:00:00');
    });

    it('não mexe na grade semanal quando recusa as preferências de cadastro concluído', function (): void {
        $clinic = onboardingClinicAt(OnboardingStep::Completed);
        $owner = onboardingOwnerFor($clinic);

        try {
            onboardingService()->setPreferences($owner, onboardingPreferencesData());
        } catch (ClinicOnboardingException) {
            // O estado gravado é o que interessa aqui.
        }

        expect(onboardingBusinessHours($clinic)->pluck('opening_time')->unique()->all())->toBe(['08:00:00']);
    });
});

describe('Retomada do cadastro interrompido', function (): void {
    it('aceita o passo em que a clínica parou', function (): void {
        $clinic = onboardingClinicAt(OnboardingStep::ClinicSetup);
        $owner = onboardingOwnerFor($clinic, ['name' => 'Ana Carolina Dona', 'cpf' => '52998224725']);

        $updated = onboardingService()->setClinicData($owner, onboardingClinicData());

        expect($updated->onboarding_step)->toBe(OnboardingStep::Preferences);
    });

    it('mantém o que os passos anteriores já gravaram ao retomar', function (): void {
        $clinic = onboardingClinicAt(OnboardingStep::ClinicSetup);
        $owner = onboardingOwnerFor($clinic, [
            'name' => 'Ana Carolina Dona',
            'cpf' => '52998224725',
            'email_verified_at' => '2026-08-01 09:00:00',
        ]);

        onboardingService()->setClinicData($owner, onboardingClinicData());

        expect($owner->fresh()->name)->toBe('Ana Carolina Dona')
            ->and($owner->fresh()->email_verified_at?->toDateTimeString())->toBe('2026-08-01 09:00:00');
    });

    it('só permite seguir para o passo seguinte depois de concluir o atual', function (): void {
        $clinic = onboardingClinicAt(OnboardingStep::ClinicSetup);
        $owner = onboardingOwnerFor($clinic);

        onboardingService()->setClinicData($owner, onboardingClinicData());
        $updated = onboardingService()->setPreferences($owner, onboardingPreferencesData());

        expect($updated->onboarding_step)->toBe(OnboardingStep::Completed);
    });
});

describe('Transacionalidade dos passos', function (): void {
    it('não deixa a senha gravada quando o avanço do passo falha', function (): void {
        $clinic = onboardingClinicAt(OnboardingStep::SettingPassword);
        $owner = onboardingOwnerFor($clinic, ['password' => 'SenhaAntiga#2026']);

        $this->mock(ClinicRepositoryInterface::class, function (MockInterface $mock) use ($clinic): void {
            $mock->shouldReceive('find')->andReturn($clinic);
            $mock->shouldReceive('update')->andThrow(new RuntimeException('falha ao gravar a clínica'));
        });

        expect(fn (): Clinic => onboardingService()->setPassword($owner, ONBOARDING_PASSWORD))
            ->toThrow(RuntimeException::class);

        expect(Hash::check('SenhaAntiga#2026', (string) onboardingRawUserColumn($owner, 'password')))->toBeTrue();
    });

    it('não deixa o e-mail verificado quando o avanço do passo da senha falha', function (): void {
        $clinic = onboardingClinicAt(OnboardingStep::SettingPassword);
        $owner = onboardingOwnerFor($clinic);

        $this->mock(ClinicRepositoryInterface::class, function (MockInterface $mock) use ($clinic): void {
            $mock->shouldReceive('find')->andReturn($clinic);
            $mock->shouldReceive('update')->andThrow(new RuntimeException('falha ao gravar a clínica'));
        });

        expect(fn (): Clinic => onboardingService()->setPassword($owner, ONBOARDING_PASSWORD))
            ->toThrow(RuntimeException::class);

        expect($owner->fresh()->email_verified_at)->toBeNull();
    });

    it('não deixa o perfil gravado quando o avanço do passo falha', function (): void {
        $clinic = onboardingClinicAt(OnboardingStep::ProfileSetup);
        $owner = onboardingOwnerFor($clinic, ['name' => 'Convidada', 'cpf' => null]);

        $this->mock(ClinicRepositoryInterface::class, function (MockInterface $mock) use ($clinic): void {
            $mock->shouldReceive('find')->andReturn($clinic);
            $mock->shouldReceive('update')->andThrow(new RuntimeException('falha ao gravar a clínica'));
        });

        expect(fn (): Clinic => onboardingService()->setProfile($owner, onboardingProfileData()))
            ->toThrow(RuntimeException::class);

        expect($owner->fresh()->only(['name', 'cpf']))->toBe(['name' => 'Convidada', 'cpf' => null]);
    });

    it('não deixa a grade semanal alterada quando a conclusão do cadastro falha', function (): void {
        $clinic = onboardingClinicAt(OnboardingStep::Preferences);
        $owner = onboardingOwnerFor($clinic);

        $this->mock(ClinicRepositoryInterface::class, function (MockInterface $mock) use ($clinic): void {
            $mock->shouldReceive('find')->andReturn($clinic);
            $mock->shouldReceive('update')->andThrow(new RuntimeException('falha ao gravar a clínica'));
        });

        expect(fn (): Clinic => onboardingService()->setPreferences($owner, onboardingPreferencesData()))
            ->toThrow(RuntimeException::class);

        expect(onboardingBusinessHours($clinic)->pluck('opening_time')->unique()->all())->toBe(['08:00:00']);
    });

    it('não avança o passo do cadastro quando a gravação do dado do passo falha', function (): void {
        $clinic = onboardingClinicAt(OnboardingStep::Preferences);
        $owner = onboardingOwnerFor($clinic);

        $this->mock(ClinicBusinessHourRepositoryInterface::class, function (MockInterface $mock): void {
            $mock->shouldReceive('seedForClinic');
            $mock->shouldReceive('applyWindowForClinic')->andThrow(new RuntimeException('falha ao aplicar a janela'));
        });

        expect(fn (): Clinic => onboardingService()->setPreferences($owner, onboardingPreferencesData()))
            ->toThrow(RuntimeException::class);

        expect($clinic->fresh()->onboarding_step)->toBe(OnboardingStep::Preferences);
    });

    it('não conclui o cadastro quando a gravação do dado do passo falha', function (): void {
        $clinic = onboardingClinicAt(OnboardingStep::Preferences);
        $owner = onboardingOwnerFor($clinic);

        $this->mock(ClinicBusinessHourRepositoryInterface::class, function (MockInterface $mock): void {
            $mock->shouldReceive('seedForClinic');
            $mock->shouldReceive('applyWindowForClinic')->andThrow(new RuntimeException('falha ao aplicar a janela'));
        });

        expect(fn (): Clinic => onboardingService()->setPreferences($owner, onboardingPreferencesData()))
            ->toThrow(RuntimeException::class);

        expect($clinic->fresh()->onboarding_completed_at)->toBeNull()
            ->and($clinic->fresh()->timezone)->not->toBe('America/Bahia');
    });
});

describe('Convite pendente na conclusão do cadastro', function (): void {
    it('descarta o convite ainda pendente do owner ao concluir o cadastro', function (): void {
        $clinic = onboardingClinicAt(OnboardingStep::Preferences);
        $owner = onboardingOwnerFor($clinic);
        $token = onboardingInviteFor($owner);

        onboardingService()->setPreferences($owner, onboardingPreferencesData());

        expect(onboardingPendingOwnerOf($token))->toBeNull();
    });

    it('mantém o convite pendente quando a conclusão do cadastro falha', function (): void {
        $clinic = onboardingClinicAt(OnboardingStep::Preferences);
        $owner = onboardingOwnerFor($clinic);
        $token = onboardingInviteFor($owner);

        $this->mock(ClinicRepositoryInterface::class, function (MockInterface $mock) use ($clinic): void {
            $mock->shouldReceive('find')->andReturn($clinic);
            $mock->shouldReceive('update')->andThrow(new RuntimeException('falha ao gravar a clínica'));
        });

        expect(fn (): Clinic => onboardingService()->setPreferences($owner, onboardingPreferencesData()))
            ->toThrow(RuntimeException::class);

        expect(onboardingPendingOwnerOf($token))->toBe($owner->id)
            ->and($clinic->fresh()->onboarding_step)->toBe(OnboardingStep::Preferences)
            ->and($clinic->fresh()->onboarding_completed_at)->toBeNull();
    });
});
