<?php

declare(strict_types=1);

use App\Enums\ClinicRole;
use App\Notifications\InviteUserNotification;
use Illuminate\Contracts\Queue\ShouldQueue;

it('InviteUserNotification envia por e-mail e é enfileirada, para não segurar a resposta do convite', function (): void {
    $notification = new InviteUserNotification('token123', 'user@test.com', 'Admin Name', 'Clínica Bela Pele', ClinicRole::Receptionist);

    expect($notification->via())->toBe(['mail'])
        ->and($notification)->toBeInstanceOf(ShouldQueue::class);
});

it('InviteUserNotification leva ao set-password com token e e-mail, sem duplicar a barra final do frontend_url', function (): void {
    config(['app.frontend_url' => 'https://clinic.luxclin.app.br/']);

    $mail = (new InviteUserNotification('abc123', 'invite@example.com', 'Convidador', 'Clínica Bela Pele', ClinicRole::Admin))->toMail();

    expect($mail->actionUrl)->toBe('https://clinic.luxclin.app.br/set-password?token=abc123&email='.urlencode('invite@example.com'));
});

it('InviteUserNotification diz quem convidou, para qual clínica e com qual papel, mantendo o prazo de 48 horas e o botão de ativação', function (): void {
    config(['app.frontend_url' => 'https://app.luxclin.app.br']);

    $mail = (new InviteUserNotification('tok', 'u@test.com', 'Maria Admin', 'Clínica Bela Pele', ClinicRole::Professional))->toMail();

    expect($mail->introLines)->toBe([
        'Maria Admin convidou você para a Clínica Bela Pele no Luxclin, como Profissional.',
        'Clique no botão abaixo para definir sua senha e ativar sua conta. O link expira em 48 horas.',
    ])
        ->and($mail->actionText)->toBe('Ativar minha conta');
});
