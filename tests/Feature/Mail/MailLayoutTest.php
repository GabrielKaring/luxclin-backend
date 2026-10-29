<?php

declare(strict_types=1);

use App\Enums\ClinicRole;
use App\Notifications\ClinicOnboardingNotification;
use App\Notifications\InviteUserNotification;
use App\Notifications\LoginLockedNotification;
use App\Notifications\PasswordChangedNotification;
use App\Notifications\PasswordResetNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Mail\Mailable;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification as NotificationFacade;

uses(RefreshDatabase::class);

function renderTransactionalMail(Notification|Mailable $mail): array
{
    $transport = Mail::mailer()->getSymfonyTransport();
    $transport->flush();

    if ($mail instanceof Mailable) {
        Mail::to('destinatario@luxclin.app.br')->send($mail);
    } else {
        NotificationFacade::route('mail', 'destinatario@luxclin.app.br')->notifyNow($mail);
    }

    $email = $transport->messages()->last()->getOriginalMessage();

    return [
        'subject' => $email->getSubject(),
        'html' => $email->getHtmlBody(),
        'text' => $email->getTextBody(),
        'from' => array_map(fn ($address) => $address->getAddress(), $email->getFrom()),
        'replyTo' => array_map(fn ($address) => $address->getAddress(), $email->getReplyTo()),
    ];
}

function transactionalMails(): array
{
    return [
        'redefinição de senha' => [
            new PasswordResetNotification('tok-reset', 'destinatario@luxclin.app.br'),
            'Redefinição de senha do Luxclin',
            'https://app.luxclin.example/reset-password?token=tok-reset',
            'Senha',
            'Crie uma nova senha para a sua conta Luxclin. O link vale uma única vez.',
            'Olá!',
        ],
        'convite de usuário' => [
            new InviteUserNotification('tok-invite', 'convidado@luxclin.app.br', 'Maria Admin', 'Clínica Bela Pele', ClinicRole::Admin),
            'Você foi convidado para o Luxclin',
            'https://app.luxclin.example/set-password?token=tok-invite&email=convidado%40luxclin.app.br',
            'Convite de equipe',
            'Ative sua conta no Luxclin pelo link do convite.',
            'Olá!',
        ],
        'onboarding de clínica' => [
            new ClinicOnboardingNotification('tok-onboarding', 'Clínica Bela Pele', 'destinatario@luxclin.app.br'),
            'Cadastre sua clínica no Luxclin',
            'https://app.luxclin.example/onboarding?token=tok-onboarding',
            'Acesso seguro',
            'A conta da sua clínica está criada. Defina a senha e conclua o cadastro.',
            'Bem-vindo ao Luxclin!',
        ],
        'senha alterada' => [
            new PasswordChangedNotification('destinatario@luxclin.app.br'),
            'Sua senha do Luxclin foi alterada',
            'https://app.luxclin.example/forgot-password',
            'Alerta de segurança',
            'A senha da sua conta no Luxclin foi alterada agora há pouco.',
            'Olá!',
        ],
        'conta travada' => [
            new LoginLockedNotification('tok-lock', 'destinatario@luxclin.app.br'),
            'Sua conta do Luxclin foi travada',
            'https://app.luxclin.example/reset-password?token=tok-lock',
            'Alerta de segurança',
            'Sua conta foi travada por tentativas de acesso com senha incorreta.',
            'Olá!',
        ],
    ];
}

it('mostra rótulo e resumo de pré-visualização no HTML e mantém o texto puro sem eles e sem marcação', function (): void {
    config([
        'app.url' => 'https://api.luxclin.example',
        'app.frontend_url' => 'https://app.luxclin.example',
    ]);

    foreach (transactionalMails() as $label => [$notification, , , $eyebrow, $preheader, $greeting]) {
        ['html' => $html, 'text' => $text] = renderTransactionalMail($notification);

        expect($html)->toMatch('#<p class="eyebrow"[^>]*>'.preg_quote(e($eyebrow), '#').'</p>#', $label)
            ->and($html)->toMatch('#<span[^>]*mso-hide: all;">'.preg_quote(e($preheader), '#').'</span>#', $label);

        expect($text)->not->toMatch('#'.preg_quote($eyebrow, '#').'#', $label)
            ->and($text)->not->toMatch('#'.preg_quote($preheader, '#').'#', $label)
            ->and($text)->not->toMatch('#<[a-zA-Z/][^>]*>#', $label)
            ->and($text)->toStartWith("# {$greeting}", $label);
    }
});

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

function highlightBoxOf(string $html): string
{
    expect($html)->toMatch('#<table class="panel"#');

    preg_match('#class="panel-item"[^>]*>(.*?)</td>#s', $html, $matches);

    return $matches[1] ?? '';
}

it('destaca a chamada com o título em negrito e só imprime o segundo parágrafo quando ele existe', function (): void {
    config([
        'app.frontend_url' => 'https://app.luxclin.example',
        'auth.onboarding_invite_expire_hours' => 24,
    ]);

    ['html' => $comCorpo, 'text' => $textoComCorpo] = renderTransactionalMail(
        new ClinicOnboardingNotification('tok-onboarding', 'Clínica Bela Pele', 'destinatario@luxclin.app.br')
    );

    $caixaComCorpo = highlightBoxOf($comCorpo);

    expect($caixaComCorpo)->toMatch('#<strong[^>]*>O link expira em 24 horas\. Depois disso será preciso solicitar um novo\.</strong>#')
        ->and($caixaComCorpo)->toContain('Se você não reconhece este cadastro, ignore este e-mail.')
        ->and(substr_count($caixaComCorpo, '<p '))->toBe(2)
        ->and($textoComCorpo)->toContain('O link expira em 24 horas. Depois disso será preciso solicitar um novo.')
        ->and($textoComCorpo)->toContain('Se você não reconhece este cadastro, ignore este e-mail.');

    ['html' => $semCorpo] = renderTransactionalMail(
        new InviteUserNotification('tok-invite', 'convidado@luxclin.app.br', 'Maria Admin', 'Clínica Bela Pele', ClinicRole::Admin)
    );

    $caixaSemCorpo = highlightBoxOf($semCorpo);

    expect($caixaSemCorpo)->toMatch('#<strong[^>]*>Se você não esperava este convite, ignore este e-mail\.</strong>#')
        ->and(substr_count($caixaSemCorpo, '<p '))->toBe(1);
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

it('envia notificação e mailable do remetente configurado com Reply-To na caixa de suporte do rodapé', function (): void {
    config(['mail.from.address' => 'remetente@luxclin.test']);

    $suporte = (string) config('mail.brand.support_address');

    ['from' => $fromNotificacao, 'replyTo' => $replyToNotificacao, 'html' => $html] = renderTransactionalMail(
        new PasswordChangedNotification('destinatario@luxclin.app.br')
    );

    ['from' => $fromMailable, 'replyTo' => $replyToMailable] = renderTransactionalMail(
        (new Mailable)->subject('Aviso')->html('<p>Aviso</p>')
    );

    expect($html)->toContain($suporte)
        ->and($fromNotificacao)->toBe(['remetente@luxclin.test'])
        ->and($replyToNotificacao)->toBe([$suporte])
        ->and($fromMailable)->toBe(['remetente@luxclin.test'])
        ->and($replyToMailable)->toBe([$suporte]);
});
