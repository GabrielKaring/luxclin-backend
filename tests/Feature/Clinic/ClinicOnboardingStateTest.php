<?php

declare(strict_types=1);

use App\Enums\OnboardingStep;
use App\Models\Clinic;
use App\Services\Clinic\ClinicProvisioningService;
use Database\Seeders\TestUsersSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;

uses(RefreshDatabase::class);

const ONBOARDING_CNPJ = '11222333000181';

beforeEach(function (): void {
    Notification::fake();
});

describe('Estado de onboarding no nascimento da clínica', function (): void {
    it('provisiona a clínica com o cadastro ainda pendente no primeiro passo, sem data de conclusão', function (): void {
        $result = app(ClinicProvisioningService::class)->provision(
            'Clínica Bem Estar',
            ONBOARDING_CNPJ,
            'Ana Dona',
            'ana@clinica.com',
        );

        $clinic = $result->clinic->fresh();

        expect($clinic->onboarding_step)->toBe(OnboardingStep::Registered)
            ->and($clinic->onboarding_completed_at)->toBeNull();
    });

    it('cria clínica de fábrica já operando, sem passo pendente', function (): void {
        $clinic = Clinic::factory()->create();

        expect($clinic->fresh()->onboarding_step)->toBe(OnboardingStep::Completed);
    });

    it('semeia a clínica de desenvolvimento já operando', function (): void {
        $this->seed(TestUsersSeeder::class);

        $clinic = Clinic::where('email', 'clinica@luxclin.app.br')->firstOrFail();

        expect($clinic->onboarding_step)->toBe(OnboardingStep::Completed);
    });
});
