<?php

declare(strict_types=1);

use App\Enums\ClinicRole;
use App\Enums\OperatorAlertType;
use App\Notifications\EmailChangeRequestedNotification;
use App\Notifications\InviteUserNotification;
use App\Notifications\OperatorAlertNotification;
use App\Notifications\TrialDeletionWarningNotification;
use Illuminate\Mail\Markdown;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Carbon;

beforeEach(function (): void {
    config(['app.frontend_url' => 'https://app.luxclin.app.br']);
});

function renderedMailOf(Notification $notification): string
{
    return (string) $notification->toMail()->render();
}

it('mostra como texto, sem link nem imagem, o Markdown digitado em nome que entra no e-mail', function (Closure $notification, string $injected): void {
    $html = renderedMailOf($notification($injected));

    expect($html)->not->toMatch('/<a[^>]+href="https:\/\/evil/')
        ->and($html)->not->toMatch('/<img[^>]+evil/')
        ->and($html)->toContain('evil.example/p');
})->with([
    'quem convidou, no convite de equipe' => fn (string $injected): InviteUserNotification => new InviteUserNotification('tok', 'convidada@luxclin.app.br', $injected, 'Clínica Bela Pele', ClinicRole::Receptionist),
    'clínica, no convite de equipe' => fn (string $injected): InviteUserNotification => new InviteUserNotification('tok', 'convidada@luxclin.app.br', 'Maria Admin', $injected, ClinicRole::Receptionist),
    'clínica, no aviso de eliminação do teste' => fn (string $injected): TrialDeletionWarningNotification => new TrialDeletionWarningNotification($injected, Carbon::parse('2027-01-20 12:00:00'), 'America/Sao_Paulo', 'owner@luxclin.app.br'),
    'e-mail pedido, no alerta de troca de e-mail' => fn (string $injected): EmailChangeRequestedNotification => new EmailChangeRequestedNotification('ana@luxclin.app.br', $injected),
    'descrição, no alerta ao operador' => fn (string $injected): OperatorAlertNotification => new OperatorAlertNotification(OperatorAlertType::TrialClinicRetained, $injected, []),
    'valor do contexto, no alerta ao operador' => fn (string $injected): OperatorAlertNotification => new OperatorAlertNotification(OperatorAlertType::TrialClinicRetained, 'Clínica retida.', ['clinic' => $injected]),
])->with([
    'link' => '[regularize aqui](https://evil.example/pagar)',
    'imagem' => '![x](https://evil.example/p.png)',
]);

it('mostra no texto puro do e-mail o nome como foi digitado, sem as barras do escape', function (): void {
    $mail = (new InviteUserNotification('tok', 'convidada@luxclin.app.br', 'joao_silva *admin*', 'Clínica Bela Pele', ClinicRole::Receptionist))->toMail();

    $text = (string) app(Markdown::class)->renderText($mail->markdown, $mail->data());

    expect($text)->toContain('joao_silva *admin*')
        ->and($text)->not->toContain('\\');
});
