<?php

declare(strict_types=1);

use App\Enums\OnboardingStep;
use App\Models\Clinic;
use App\Services\Clinic\ClinicProvisioningService;
use Database\Seeders\TestUsersSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;

uses(RefreshDatabase::class);

const ONBOARDING_CNPJ = '11222333000181';

beforeEach(function (): void {
    Notification::fake();
});

function rawOnboardingStep(Clinic $clinic): ?string
{
    return DB::table('clinics')->where('id', $clinic->id)->value('onboarding_step');
}

describe('Estado de onboarding no nascimento da clínica', function (): void {
    it('provisiona a clínica com o cadastro ainda pendente no primeiro passo', function (): void {
        $result = app(ClinicProvisioningService::class)->provision(
            'Clínica Bem Estar',
            ONBOARDING_CNPJ,
            'Ana Dona',
            'ana@clinica.com',
        );

        expect($result->clinic->fresh()->onboarding_step)->toBe(OnboardingStep::Registered);
    });

    it('grava o passo pendente da clínica provisionada como string na coluna', function (): void {
        $result = app(ClinicProvisioningService::class)->provision(
            'Clínica Bem Estar',
            ONBOARDING_CNPJ,
            'Ana Dona',
            'ana@clinica.com',
        );

        expect(rawOnboardingStep($result->clinic))->toBe('registered');
    });

    it('não marca data de conclusão na clínica que acabou de ser provisionada', function (): void {
        $result = app(ClinicProvisioningService::class)->provision(
            'Clínica Bem Estar',
            ONBOARDING_CNPJ,
            'Ana Dona',
            'ana@clinica.com',
        );

        expect($result->clinic->fresh()->onboarding_completed_at)->toBeNull();
    });

    it('mantém o owner provisionado sem cadastro concluído', function (): void {
        $result = app(ClinicProvisioningService::class)->provision(
            'Clínica Bem Estar',
            ONBOARDING_CNPJ,
            'Ana Dona',
            'ana@clinica.com',
        );

        expect($result->clinic->fresh()->onboarding_step->isCompleted())->toBeFalse();
    });

    it('cria clínica de fábrica já operando, sem passo pendente', function (): void {
        $clinic = Clinic::factory()->create();

        expect($clinic->fresh()->onboarding_step)->toBe(OnboardingStep::Completed);
    });

    it('aplica o default da coluna em insert que não informa o passo', function (): void {
        $clinic = Clinic::factory()->create();

        expect(rawOnboardingStep($clinic))->toBe('completed');
    });

    it('semeia a clínica de desenvolvimento já operando', function (): void {
        $this->seed(TestUsersSeeder::class);

        $clinic = Clinic::where('email', 'clinica@luxclin.app.br')->firstOrFail();

        expect($clinic->onboarding_step)->toBe(OnboardingStep::Completed);
    });
});

describe('Cast do passo de onboarding no model', function (): void {
    it('devolve o passo lido do banco como enum, e não como string', function (): void {
        $clinic = Clinic::factory()->create(['onboarding_step' => OnboardingStep::ProfileSetup]);

        expect($clinic->fresh()->onboarding_step)->toBeInstanceOf(OnboardingStep::class)
            ->toBe(OnboardingStep::ProfileSetup);
    });

    it('persiste o valor de string correspondente ao enum atribuído', function (OnboardingStep $step): void {
        $clinic = Clinic::factory()->create();

        $clinic->update(['onboarding_step' => $step]);

        expect(rawOnboardingStep($clinic))->toBe($step->value);
    })->with([
        'setting_password' => OnboardingStep::SettingPassword,
        'profile_setup' => OnboardingStep::ProfileSetup,
        'clinic_setup' => OnboardingStep::ClinicSetup,
        'preferences' => OnboardingStep::Preferences,
        'completed' => OnboardingStep::Completed,
    ]);

    it('reconstrói o enum a partir do valor de string atribuído em massa', function (): void {
        $clinic = Clinic::factory()->create(['onboarding_step' => 'clinic_setup']);

        expect($clinic->fresh()->onboarding_step)->toBe(OnboardingStep::ClinicSetup);
    });

    it('devolve a data de conclusão como Carbon', function (): void {
        Carbon::setTestNow('2026-08-18 09:30:00');

        $clinic = Clinic::factory()->create([
            'onboarding_step' => OnboardingStep::Completed,
            'onboarding_completed_at' => now(),
        ]);

        expect($clinic->fresh()->onboarding_completed_at)->toBeInstanceOf(Carbon::class)
            ->and($clinic->fresh()->onboarding_completed_at->toDateTimeString())->toBe('2026-08-18 09:30:00');
    });

    it('mantém nula a data de conclusão de clínica sem onboarding registrado', function (): void {
        $clinic = Clinic::factory()->create();

        expect($clinic->fresh()->onboarding_completed_at)->toBeNull();
    });
});

describe('Dados de cadastro da clínica', function (): void {
    it('persiste razão social e endereço estruturado por atribuição em massa', function (): void {
        $clinic = Clinic::factory()->create([
            'legal_name' => 'Bem Estar Serviços Médicos LTDA',
            'zip_code' => '01310-100',
            'street' => 'Avenida Paulista',
            'number' => '1000',
            'complement' => 'Sala 42',
            'district' => 'Bela Vista',
            'city' => 'São Paulo',
            'state' => 'SP',
        ]);

        expect($clinic->fresh()->only([
            'legal_name', 'zip_code', 'street', 'number', 'complement', 'district', 'city', 'state',
        ]))->toBe([
            'legal_name' => 'Bem Estar Serviços Médicos LTDA',
            'zip_code' => '01310-100',
            'street' => 'Avenida Paulista',
            'number' => '1000',
            'complement' => 'Sala 42',
            'district' => 'Bela Vista',
            'city' => 'São Paulo',
            'state' => 'SP',
        ]);
    });

    it('aceita clínica sem endereço informado', function (): void {
        $clinic = Clinic::factory()->create()->fresh();

        expect($clinic->legal_name)->toBeNull()
            ->and($clinic->zip_code)->toBeNull()
            ->and($clinic->street)->toBeNull()
            ->and($clinic->city)->toBeNull()
            ->and($clinic->state)->toBeNull();
    });
});
