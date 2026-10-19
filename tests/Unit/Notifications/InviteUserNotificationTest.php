<?php

declare(strict_types=1);

use App\Notifications\InviteUserNotification;
use Illuminate\Contracts\Queue\ShouldQueue;

it('InviteUserNotification envia por e-mail e é enfileirada, para não segurar a resposta do convite', function (): void {
    $notification = new InviteUserNotification('token123', 'user@test.com', 'Admin Name');

    expect($notification->via())->toBe(['mail'])
        ->and($notification)->toBeInstanceOf(ShouldQueue::class);
});

it('InviteUserNotification leva ao set-password com token e e-mail, sem duplicar a barra final do frontend_url', function (): void {
    config(['app.frontend_url' => 'https://clinic.luxclin.app.br/']);

    $mail = (new InviteUserNotification('abc123', 'invite@example.com', 'Convidador'))->toMail();

    expect($mail->actionUrl)->toBe('https://clinic.luxclin.app.br/set-password?token=abc123&email='.urlencode('invite@example.com'));
});

it('InviteUserNotification toMail inclui nome do convidador na mensagem', function (): void {
    config(['app.frontend_url' => 'https://app.luxclin.app.br']);

    $notification = new InviteUserNotification('tok', 'u@test.com', 'Maria Admin');

    $mail = $notification->toMail();

    $lines = $mail->introLines;

    expect(implode(' ', $lines))->toContain('Maria Admin');
});
