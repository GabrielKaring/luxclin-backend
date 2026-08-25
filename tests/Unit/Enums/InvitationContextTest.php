<?php

declare(strict_types=1);

use App\Enums\InvitationContext;

describe('InvitationContext — valores persistidos', function (): void {
    it('expõe exatamente os valores aceitos pela coluna context', function (): void {
        expect(array_column(InvitationContext::cases(), 'value'))->toBe([
            'clinic_onboarding',
            'password_reset',
        ]);
    });

    it('recusa valor fora do conjunto fechado', function (string $raw): void {
        expect(InvitationContext::tryFrom($raw))->toBeNull();
    })->with(['CLINIC_ONBOARDING', 'PASSWORD_RESET', 'password-reset', 'reset', 'onboarding', '']);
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

    it('não empresta a janela de um contexto para o outro', function (): void {
        config([
            'auth.onboarding_invite_expire_hours' => 24,
            'auth.password_reset_expire_minutes' => 15,
        ]);

        expect(InvitationContext::PASSWORD_RESET->expiresInMinutes())
            ->not->toBe(InvitationContext::CLINIC_ONBOARDING->expiresInMinutes());

        config(['auth.password_reset_expire_minutes' => 30]);

        expect(InvitationContext::CLINIC_ONBOARDING->expiresInMinutes())->toBe(1440);
    });
});
