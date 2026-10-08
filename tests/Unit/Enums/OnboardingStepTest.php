<?php

declare(strict_types=1);

use App\Enums\OnboardingStep;

it('cabe no limite de 20 caracteres da coluna onboarding_step', function (): void {
    foreach (OnboardingStep::cases() as $step) {
        expect(strlen($step->value))->toBeLessThanOrEqual(20);
    }
});

it('trata como submetível apenas os quatro passos de formulário', function (): void {
    $submetiveis = array_values(array_filter(
        OnboardingStep::cases(),
        fn (OnboardingStep $step): bool => $step->isSubmittable(),
    ));

    expect($submetiveis)->toBe([
        OnboardingStep::SettingPassword,
        OnboardingStep::ProfileSetup,
        OnboardingStep::ClinicSetup,
        OnboardingStep::Preferences,
    ]);
});

it('aceita apenas o próprio passo pendente e só quando ele é de formulário, recusando o passo à frente e o já vencido', function (): void {
    foreach (OnboardingStep::cases() as $current) {
        $aceitos = array_values(array_filter(
            OnboardingStep::cases(),
            fn (OnboardingStep $submitted): bool => $current->accepts($submitted),
        ));

        expect($aceitos)->toBe($current->isSubmittable() ? [$current] : [], $current->value);
    }
});

it('percorre a sequência inteira a partir de registered sem repetir passo e para em completed', function (): void {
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

it('reconhece como concluído somente o passo completed', function (): void {
    $concluidos = array_values(array_filter(
        OnboardingStep::cases(),
        fn (OnboardingStep $step): bool => $step->isCompleted(),
    ));

    expect($concluidos)->toBe([OnboardingStep::Completed]);
});
