<?php

declare(strict_types=1);

use App\Notifications\ClinicOnboardingNotification;
use App\Notifications\InviteUserNotification;
use App\Notifications\LoginLockedNotification;
use App\Notifications\PasswordChangedNotification;
use App\Notifications\PasswordResetNotification;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification as NotificationFacade;

function renderTransactionalMail(Notification $notification): array
{
    $transport = Mail::mailer()->getSymfonyTransport();
    $transport->flush();

    NotificationFacade::route('mail', 'destinatario@luxclin.app.br')->notifyNow($notification);

    $email = $transport->messages()->last()->getOriginalMessage();

    return [
        'subject' => $email->getSubject(),
        'html' => $email->getHtmlBody(),
        'text' => $email->getTextBody(),
    ];
}

function transactionalMails(): array
{
    return [
        'redefinição de senha' => [
            new PasswordResetNotification('tok-reset', 'destinatario@luxclin.app.br'),
            'Redefinição de senha do Luxclin',
            'https://app.luxclin.example/reset-password?token=tok-reset',
        ],
        'convite de usuário' => [
            new InviteUserNotification('tok-invite', 'convidado@luxclin.app.br', 'Maria Admin'),
            'Você foi convidado para o Luxclin',
            'https://app.luxclin.example/set-password?token=tok-invite&email=convidado%40luxclin.app.br',
        ],
        'onboarding de clínica' => [
            new ClinicOnboardingNotification('tok-onboarding', 'Clínica Bela Pele', 'destinatario@luxclin.app.br'),
            'Cadastre sua clínica no Luxclin',
            'https://app.luxclin.example/onboarding?token=tok-onboarding',
        ],
        'senha alterada' => [
            new PasswordChangedNotification('destinatario@luxclin.app.br'),
            'Sua senha do Luxclin foi alterada',
            'https://app.luxclin.example/forgot-password',
        ],
        'conta travada' => [
            new LoginLockedNotification('tok-lock', 'destinatario@luxclin.app.br'),
            'Sua conta do Luxclin foi travada',
            'https://app.luxclin.example/reset-password?token=tok-lock',
        ],
    ];
}

it('mantém assunto e link de ação, oferece o link em texto puro e não deixa sobra do template padrão', function (): void {
    config([
        'app.url' => 'https://api.luxclin.example',
        'app.frontend_url' => 'https://app.luxclin.example',
    ]);

    foreach (transactionalMails() as $label => [$notification, $subject, $actionUrl]) {
        ['subject' => $renderedSubject, 'html' => $html, 'text' => $text] = renderTransactionalMail($notification);

        expect($renderedSubject)->toBe($subject, $label);

        expect($html)->toContain(e($actionUrl))
            ->and($text)->toContain($actionUrl);

        foreach (['Hello!', 'Whoops!', 'Regards,', 'All rights reserved', 'having trouble clicking'] as $leftover) {
            expect($html)->not->toContain($leftover)
                ->and($text)->not->toContain($leftover);
        }
    }
});

it('aponta o logotipo do cabeçalho para o frontend, e não para o host da API', function (): void {
    config([
        'app.url' => 'https://api.luxclin.example',
        'app.frontend_url' => 'https://app.luxclin.example',
    ]);

    ['html' => $html] = renderTransactionalMail(new PasswordResetNotification('tok-reset', 'destinatario@luxclin.app.br'));

    expect($html)->toMatch('#<a href="https://app\.luxclin\.example" class="brand-name"#')
        ->and($html)->not->toContain('api.luxclin.example');
});

it('imprime o endereço de suporte da configuração e só mostra a linha legal quando ela está preenchida', function (): void {
    config([
        'mail.brand.support_address' => 'ajuda@clinica.example',
        'mail.brand.legal_line' => null,
    ]);

    ['html' => $html, 'text' => $text] = renderTransactionalMail(new PasswordChangedNotification('destinatario@luxclin.app.br'));

    expect($html)->toContain('ajuda@clinica.example')
        ->and($text)->toContain('ajuda@clinica.example')
        ->and($html)->not->toContain('suporte@luxclin.app.br')
        ->and($text)->not->toContain('suporte@luxclin.app.br')
        ->and($html)->not->toContain('CNPJ')
        ->and($text)->not->toContain('CNPJ');

    config(['mail.brand.legal_line' => 'Luxclin Tecnologia LTDA - CNPJ 00.000.000/0001-00']);

    ['html' => $htmlComLinhaLegal, 'text' => $textComLinhaLegal] = renderTransactionalMail(new PasswordChangedNotification('destinatario@luxclin.app.br'));

    expect($htmlComLinhaLegal)->toContain('Luxclin Tecnologia LTDA - CNPJ 00.000.000/0001-00')
        ->and($textComLinhaLegal)->toContain('Luxclin Tecnologia LTDA - CNPJ 00.000.000/0001-00');
});
