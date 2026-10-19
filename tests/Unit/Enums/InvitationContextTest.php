<?php

declare(strict_types=1);

use App\Enums\InvitationContext;

it('lê a janela de cada contexto da própria configuração, sem emprestar a de outro, e converte em minutos a do onboarding', function (): void {
    config([
        'auth.onboarding_invite_expire_hours' => 48,
        'auth.password_reset_expire_minutes' => 30,
        'auth.login_lock_link_expire_minutes' => 120,
        'auth.email_change_expire_minutes' => 45,
    ]);

    expect(InvitationContext::CLINIC_ONBOARDING->expiresInMinutes())->toBe(2880)
        ->and(InvitationContext::PASSWORD_RESET->expiresInMinutes())->toBe(30)
        ->and(InvitationContext::LOGIN_LOCK->expiresInMinutes())->toBe(120)
        ->and(InvitationContext::EMAIL_CHANGE->expiresInMinutes())->toBe(45);
});

it('aceita só o link da redefinição e o do travamento de login, e nunca o do onboarding ou da troca de e-mail', function (): void {
    expect(InvitationContext::concludingPasswordReset())->toBe([
        InvitationContext::PASSWORD_RESET,
        InvitationContext::LOGIN_LOCK,
    ]);
});
