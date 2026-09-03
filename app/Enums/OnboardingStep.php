<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * Passo do cadastro da clínica recém-provisionada. A coluna guarda o passo que o
 * owner ainda precisa concluir, não o último que ele concluiu — é o que permite
 * retomar de onde parou.
 */
enum OnboardingStep: string
{
    case Registered = 'registered';

    case SettingPassword = 'setting_password';

    case ProfileSetup = 'profile_setup';

    case ClinicSetup = 'clinic_setup';

    case Preferences = 'preferences';

    case Completed = 'completed';

    /**
     * Quem resolve `registered` é a abertura do link, e depois de `completed` não
     * há o que submeter.
     */
    public function isSubmittable(): bool
    {
        return match ($this) {
            self::SettingPassword, self::ProfileSetup, self::ClinicSetup, self::Preferences => true,
            self::Registered, self::Completed => false,
        };
    }

    /**
     * Um passo à frente pularia etapa, e um já vencido reescreveria o que ficou pronto.
     */
    public function accepts(self $submitted): bool
    {
        return $this === $submitted && $submitted->isSubmittable();
    }

    public function next(): ?self
    {
        return match ($this) {
            self::Registered => self::SettingPassword,
            self::SettingPassword => self::ProfileSetup,
            self::ProfileSetup => self::ClinicSetup,
            self::ClinicSetup => self::Preferences,
            self::Preferences => self::Completed,
            self::Completed => null,
        };
    }

    public function isCompleted(): bool
    {
        return $this === self::Completed;
    }
}
