<?php

declare(strict_types=1);

use App\Enums\InvitationContext;
use App\Enums\OnboardingStep;
use App\Enums\Weekday;
use App\Exceptions\ClinicOnboardingException;
use App\Models\Clinic;
use App\Models\ClinicBusinessHour;
use App\Models\User;
use App\Repositories\Contracts\ClinicRepositoryInterface;
use App\Repositories\Contracts\InvitationTokenRepositoryInterface;
use App\Services\Clinic\ClinicOnboardingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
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

function onboardingRawUserColumn(User $owner, string $column): mixed
{
    return DB::table('users')->where('id', $owner->id)->value($column);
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
    it('marca o e-mail do owner como verificado', function (): void {
        Carbon::setTestNow('2026-08-18 10:15:00');

        $clinic = onboardingClinicAt(OnboardingStep::SettingPassword);
        $owner = onboardingOwnerFor($clinic);

        onboardingService()->setPassword($owner, ONBOARDING_PASSWORD);

        expect($owner->fresh()->email_verified_at?->toDateTimeString())->toBe('2026-08-18 10:15:00');
    });
});

describe('Passo do perfil', function (): void {
    it('normaliza o CPF mascarado para apenas dígitos', function (): void {
        $clinic = onboardingClinicAt(OnboardingStep::ProfileSetup);
        $owner = onboardingOwnerFor($clinic);

        onboardingService()->setProfile($owner, onboardingProfileData(['cpf' => '529.982.247-25']));

        expect($owner->fresh()->cpf)->toBe('52998224725');
    });
});

describe('Passo dos dados da clínica', function (): void {
    it('grava razão social, telefone e endereço estruturado', function (): void {
        $clinic = onboardingClinicAt(OnboardingStep::ClinicSetup, ['document' => null]);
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
        $clinic = onboardingClinicAt(OnboardingStep::ClinicSetup, ['document' => null]);
        $owner = onboardingOwnerFor($clinic);
        $data = onboardingClinicData();
        unset($data['complement']);

        onboardingService()->setClinicData($owner, $data);

        expect($clinic->fresh()->complement)->toBeNull();
    });

    it('recusa no campo do CNPJ o documento que outra clínica gravou depois da validação', function (): void {
        onboardingClinicAt(OnboardingStep::Completed, ['document' => '11222333000181']);
        $clinic = onboardingClinicAt(OnboardingStep::ClinicSetup, ['document' => null, 'legal_name' => null]);
        $owner = onboardingOwnerFor($clinic);

        try {
            onboardingService()->setClinicData($owner, onboardingClinicData());
            $this->fail('O CNPJ de outra clínica foi aceito.');
        } catch (ValidationException $e) {
            expect($e->errors())->toBe(['document' => ['Este CNPJ já está cadastrado em outra clínica.']]);
        }

        expect($clinic->fresh()->document)->toBeNull()
            ->and($clinic->fresh()->legal_name)->toBeNull()
            ->and($clinic->fresh()->onboarding_step)->toBe(OnboardingStep::ClinicSetup);
    });
});

describe('Passo das preferências', function (): void {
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
});

describe('Recusa de passo fora de ordem', function (): void {
    it('recusa a senha enviada antes de abrir o link do convite', function (): void {
        $clinic = onboardingClinicAt(OnboardingStep::Registered);
        $owner = onboardingOwnerFor($clinic);

        expect(fn (): Clinic => onboardingService()->setPassword($owner, ONBOARDING_PASSWORD))
            ->toThrow(ClinicOnboardingException::class);
    });
});

describe('Transacionalidade dos passos', function (): void {
    it('não deixa a senha gravada nem o e-mail verificado quando o avanço do passo falha', function (): void {
        $clinic = onboardingClinicAt(OnboardingStep::SettingPassword);
        $owner = onboardingOwnerFor($clinic, ['password' => 'SenhaAntiga#2026']);

        $this->mock(ClinicRepositoryInterface::class, function (MockInterface $mock) use ($clinic): void {
            $mock->shouldReceive('find')->andReturn($clinic);
            $mock->shouldReceive('update')->andThrow(new RuntimeException('falha ao gravar a clínica'));
        });

        expect(fn (): Clinic => onboardingService()->setPassword($owner, ONBOARDING_PASSWORD))
            ->toThrow(RuntimeException::class);

        expect(Hash::check('SenhaAntiga#2026', (string) onboardingRawUserColumn($owner, 'password')))->toBeTrue()
            ->and($owner->fresh()->email_verified_at)->toBeNull();
    });
});

describe('Convite pendente na conclusão do cadastro', function (): void {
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
