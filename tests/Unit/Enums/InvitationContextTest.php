<?php

declare(strict_types=1);

use App\Enums\InvitationContext;

describe('InvitationContext — valores persistidos', function (): void {
    it('expõe exatamente os valores aceitos pela coluna context', function (): void {
        expect(array_column(InvitationContext::cases(), 'value'))->toBe([
            'clinic_onboarding',
            'password_reset',
            'login_lock',
            'email_change',
        ]);
    });

    it('recusa valor fora do conjunto fechado', function (string $raw): void {
        expect(InvitationContext::tryFrom($raw))->toBeNull();
    })->with(['CLINIC_ONBOARDING', 'PASSWORD_RESET', 'LOGIN_LOCK', 'password-reset', 'login-lock', 'lock', 'reset', 'onboarding', '']);
});

describe('InvitationContext — janela de validade', function (): void {
    it('dá quinze minutos ao link de redefinição de senha', function (): void {
        config(['auth.password_reset_expire_minutes' => 15]);

        expect(InvitationContext::PASSWORD_RESET->expiresInMinutes())->toBe(15);
    });

    it('acompanha a janela configurada para a redefinição de senha', function (int $minutes): void {
        config(['auth.password_reset_expire_minutes' => $minutes]);

        expect(InvitationContext::PASSWORD_RESET->expiresInMinutes())->toBe($minutes);
    })->with([5, 30, 60]);

    it('mantém em um dia o convite de onboarding com a configuração padrão', function (): void {
        config(['auth.onboarding_invite_expire_hours' => 24]);

        expect(InvitationContext::CLINIC_ONBOARDING->expiresInMinutes())->toBe(1440);
    });

    it('converte em minutos a janela do onboarding, que a configuração declara em horas', function (int $hours, int $minutes): void {
        config(['auth.onboarding_invite_expire_hours' => $hours]);

        expect(InvitationContext::CLINIC_ONBOARDING->expiresInMinutes())->toBe($minutes);
    })->with([
        '1 hora' => [1, 60],
        '48 horas' => [48, 2880],
        '72 horas' => [72, 4320],
    ]);

    it('não deixa contexto algum sem janela declarada', function (): void {
        foreach (InvitationContext::cases() as $context) {
            expect($context->expiresInMinutes())->toBeGreaterThan(0);
        }
    });

    it('dá uma hora ao link do travamento de login com a configuração padrão', function (): void {
        config(['auth.login_lock_link_expire_minutes' => 60]);

        expect(InvitationContext::LOGIN_LOCK->expiresInMinutes())->toBe(60);
    });

    it('acompanha a janela configurada para o link do travamento de login', function (int $minutes): void {
        config(['auth.login_lock_link_expire_minutes' => $minutes]);

        expect(InvitationContext::LOGIN_LOCK->expiresInMinutes())->toBe($minutes);
    })->with([15, 30, 120]);

    it('não empresta a janela de um contexto para o outro', function (): void {
        config([
            'auth.onboarding_invite_expire_hours' => 24,
            'auth.password_reset_expire_minutes' => 15,
            'auth.login_lock_link_expire_minutes' => 60,
        ]);

        expect(InvitationContext::PASSWORD_RESET->expiresInMinutes())
            ->not->toBe(InvitationContext::CLINIC_ONBOARDING->expiresInMinutes());

        config(['auth.password_reset_expire_minutes' => 30]);

        expect(InvitationContext::CLINIC_ONBOARDING->expiresInMinutes())->toBe(1440)
            ->and(InvitationContext::LOGIN_LOCK->expiresInMinutes())->toBe(60);
    });
});

describe('InvitationContext — links que concluem a redefinição de senha', function (): void {
    it('aceita só o link da redefinição e o do travamento de login, e nunca o do onboarding ou da troca de e-mail', function (): void {
        expect(InvitationContext::concludingPasswordReset())->toBe([
            InvitationContext::PASSWORD_RESET,
            InvitationContext::LOGIN_LOCK,
        ]);
    });
});
