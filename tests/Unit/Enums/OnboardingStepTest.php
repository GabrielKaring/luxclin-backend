<?php

declare(strict_types=1);

use App\Enums\OnboardingStep;

describe('OnboardingStep — valores persistidos', function (): void {
    it('expõe exatamente os valores aceitos pela coluna onboarding_step, na ordem da sequência', function (): void {
        expect(array_column(OnboardingStep::cases(), 'value'))->toBe([
            'registered',
            'setting_password',
            'profile_setup',
            'clinic_setup',
            'preferences',
            'completed',
        ]);
    });

    it('recusa valor fora do conjunto fechado', function (string $raw): void {
        expect(OnboardingStep::tryFrom($raw))->toBeNull();
    })->with(['REGISTERED', 'Completed', 'password', 'finished', 'clinic-setup', '']);

    it('reconstrói o case a partir da string gravada na coluna', function (string $raw, OnboardingStep $expected): void {
        expect(OnboardingStep::from($raw))->toBe($expected);
    })->with([
        'registered' => ['registered', OnboardingStep::Registered],
        'setting_password' => ['setting_password', OnboardingStep::SettingPassword],
        'profile_setup' => ['profile_setup', OnboardingStep::ProfileSetup],
        'clinic_setup' => ['clinic_setup', OnboardingStep::ClinicSetup],
        'preferences' => ['preferences', OnboardingStep::Preferences],
        'completed' => ['completed', OnboardingStep::Completed],
    ]);

    it('cabe no limite de 20 caracteres da coluna', function (OnboardingStep $step): void {
        expect(strlen($step->value))->toBeLessThanOrEqual(20);
    })->with(OnboardingStep::cases());
});

describe('OnboardingStep — passos submetíveis', function (): void {
    it('trata como submetível apenas os quatro passos de formulário', function (OnboardingStep $step, bool $expected): void {
        expect($step->isSubmittable())->toBe($expected);
    })->with([
        'registered' => [OnboardingStep::Registered, false],
        'setting_password' => [OnboardingStep::SettingPassword, true],
        'profile_setup' => [OnboardingStep::ProfileSetup, true],
        'clinic_setup' => [OnboardingStep::ClinicSetup, true],
        'preferences' => [OnboardingStep::Preferences, true],
        'completed' => [OnboardingStep::Completed, false],
    ]);
});

describe('OnboardingStep — guarda de submissão', function (): void {
    it('aceita a submissão do passo pendente quando ele é de formulário', function (OnboardingStep $current): void {
        expect($current->accepts($current))->toBeTrue();
    })->with([
        'setting_password' => OnboardingStep::SettingPassword,
        'profile_setup' => OnboardingStep::ProfileSetup,
        'clinic_setup' => OnboardingStep::ClinicSetup,
        'preferences' => OnboardingStep::Preferences,
    ]);

    it('recusa submissão de passo à frente, que pularia etapa', function (OnboardingStep $current, OnboardingStep $submitted): void {
        expect($current->accepts($submitted))->toBeFalse();
    })->with([
        'pendente em setting_password, submete profile_setup' => [OnboardingStep::SettingPassword, OnboardingStep::ProfileSetup],
        'pendente em setting_password, submete preferences' => [OnboardingStep::SettingPassword, OnboardingStep::Preferences],
        'pendente em profile_setup, submete clinic_setup' => [OnboardingStep::ProfileSetup, OnboardingStep::ClinicSetup],
        'pendente em clinic_setup, submete preferences' => [OnboardingStep::ClinicSetup, OnboardingStep::Preferences],
        'pendente em registered, submete setting_password' => [OnboardingStep::Registered, OnboardingStep::SettingPassword],
    ]);

    it('recusa submissão de passo já vencido, que reescreveria o concluído', function (OnboardingStep $current, OnboardingStep $submitted): void {
        expect($current->accepts($submitted))->toBeFalse();
    })->with([
        'pendente em profile_setup, submete setting_password' => [OnboardingStep::ProfileSetup, OnboardingStep::SettingPassword],
        'pendente em clinic_setup, submete profile_setup' => [OnboardingStep::ClinicSetup, OnboardingStep::ProfileSetup],
        'pendente em preferences, submete setting_password' => [OnboardingStep::Preferences, OnboardingStep::SettingPassword],
        'pendente em completed, submete preferences' => [OnboardingStep::Completed, OnboardingStep::Preferences],
    ]);

    it('recusa passo não submetível mesmo quando idêntico ao pendente', function (OnboardingStep $step): void {
        expect($step->accepts($step))->toBeFalse();
    })->with([
        'registered' => OnboardingStep::Registered,
        'completed' => OnboardingStep::Completed,
    ]);

    it('aceita apenas o próprio passo, qualquer que seja o pendente', function (OnboardingStep $current): void {
        $aceitos = array_values(array_filter(
            OnboardingStep::cases(),
            fn (OnboardingStep $submitted): bool => $current->accepts($submitted),
        ));

        expect($aceitos)->toBe($current->isSubmittable() ? [$current] : []);
    })->with(OnboardingStep::cases());
});

describe('OnboardingStep — avanço na sequência', function (): void {
    it('avança para o passo seguinte da sequência', function (OnboardingStep $current, ?OnboardingStep $expected): void {
        expect($current->next())->toBe($expected);
    })->with([
        'registered' => [OnboardingStep::Registered, OnboardingStep::SettingPassword],
        'setting_password' => [OnboardingStep::SettingPassword, OnboardingStep::ProfileSetup],
        'profile_setup' => [OnboardingStep::ProfileSetup, OnboardingStep::ClinicSetup],
        'clinic_setup' => [OnboardingStep::ClinicSetup, OnboardingStep::Preferences],
        'preferences' => [OnboardingStep::Preferences, OnboardingStep::Completed],
    ]);

    it('não tem passo seguinte depois de concluído', function (): void {
        expect(OnboardingStep::Completed->next())->toBeNull();
    });

    it('percorre a sequência inteira a partir de registered sem repetir passo', function (): void {
        $percorridos = [];
        $step = OnboardingStep::Registered;

        while ($step !== null) {
            $percorridos[] = $step->value;
            $step = $step->next();
        }

        expect($percorridos)->toBe([
            'registered',
            'setting_password',
            'profile_setup',
            'clinic_setup',
            'preferences',
            'completed',
        ]);
    });
});

describe('OnboardingStep — conclusão', function (): void {
    it('reconhece como concluído somente o passo completed', function (OnboardingStep $step, bool $expected): void {
        expect($step->isCompleted())->toBe($expected);
    })->with([
        'registered' => [OnboardingStep::Registered, false],
        'setting_password' => [OnboardingStep::SettingPassword, false],
        'profile_setup' => [OnboardingStep::ProfileSetup, false],
        'clinic_setup' => [OnboardingStep::ClinicSetup, false],
        'preferences' => [OnboardingStep::Preferences, false],
        'completed' => [OnboardingStep::Completed, true],
    ]);

    it('é o único passo sem sucessor', function (): void {
        $semSucessor = array_values(array_filter(
            OnboardingStep::cases(),
            fn (OnboardingStep $step): bool => $step->next() === null,
        ));

        expect($semSucessor)->toBe([OnboardingStep::Completed]);
    });
});
