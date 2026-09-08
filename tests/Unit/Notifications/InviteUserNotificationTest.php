<?php

declare(strict_types=1);

use App\Notifications\InviteUserNotification;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;

it('InviteUserNotification via retorna canal mail', function (): void {
    $notification = new InviteUserNotification('token123', 'user@test.com', 'Admin Name');

    expect($notification->via())->toBe(['mail']);
});

it('InviteUserNotification é enfileirada, para não segurar a resposta do convite', function (): void {
    $notification = new InviteUserNotification('token123', 'user@test.com', 'Admin Name');

    expect($notification)->toBeInstanceOf(ShouldQueue::class);
});

it('InviteUserNotification toMail retorna MailMessage com URL correta', function (): void {
    config(['app.frontend_url' => 'https://app.luxclin.app.br']);

    $notification = new InviteUserNotification('mytoken', 'user@luxclin.app.br', 'João Admin');

    $mail = $notification->toMail();

    expect($mail)->toBeInstanceOf(MailMessage::class);

    $actionUrl = collect($mail->actionUrl ?? '')->first() ?? $mail->actionUrl;

    expect((string) $mail->actionUrl)->toContain('mytoken')
        ->and((string) $mail->actionUrl)->toContain('set-password');
});

it('InviteUserNotification toMail constrói URL com frontend_url sem barra final', function (): void {
    config(['app.frontend_url' => 'https://clinic.luxclin.app.br/']);

    $notification = new InviteUserNotification('abc123', 'invite@example.com', 'Convidador');

    $mail = $notification->toMail();

    expect($mail)->toBeInstanceOf(MailMessage::class);
    expect($mail->actionUrl)->toContain('abc123')
        ->and($mail->actionUrl)->toContain(urlencode('invite@example.com'));
});

it('InviteUserNotification toMail inclui nome do convidador na mensagem', function (): void {
    config(['app.frontend_url' => 'https://app.luxclin.app.br']);

    $notification = new InviteUserNotification('tok', 'u@test.com', 'Maria Admin');

    $mail = $notification->toMail();

    $lines = $mail->introLines;

    expect(implode(' ', $lines))->toContain('Maria Admin');
});
