<?php

declare(strict_types=1);

use App\Notifications\ClinicOnboardingNotification;
use Illuminate\Contracts\Queue\ShouldQueue;

beforeEach(function (): void {
    config(['app.frontend_url' => 'https://app.luxclin.app.br']);
});

it('envia por e-mail e é enfileirada', function (): void {
    $notification = new ClinicOnboardingNotification('tok', 'Clínica Bem Estar', 'owner@clinica.com');

    expect($notification->via())->toBe(['mail'])
        ->and($notification)->toBeInstanceOf(ShouldQueue::class);
});

it('leva o convidado para o onboarding com o token', function (): void {
    $mail = (new ClinicOnboardingNotification('tok-abc-123', 'Clínica Bem Estar', 'owner@clinica.com'))->toMail();

    expect($mail->actionUrl)->toBe('https://app.luxclin.app.br/onboarding?token=tok-abc-123');
});

it('escapa token com caractere especial', function (): void {
    $mail = (new ClinicOnboardingNotification('a+b/c=', 'Clínica Bem Estar', 'owner@clinica.com'))->toMail();

    expect($mail->actionUrl)->toBe('https://app.luxclin.app.br/onboarding?token='.urlencode('a+b/c='));
});

it('não duplica a barra quando a URL do frontend termina em barra', function (): void {
    config(['app.frontend_url' => 'https://app.luxclin.app.br/']);

    $mail = (new ClinicOnboardingNotification('tok', 'Clínica Bem Estar', 'owner@clinica.com'))->toMail();

    expect($mail->actionUrl)->toBe('https://app.luxclin.app.br/onboarding?token=tok');
});

it('anuncia o prazo que está na configuração, e não um valor fixo no texto', function (int $hours): void {
    config(['auth.onboarding_invite_expire_hours' => $hours]);

    $mail = (new ClinicOnboardingNotification('tok', 'Clínica Bem Estar', 'owner@clinica.com'))->toMail();

    expect($mail->viewData['highlightHeading'])->toContain("expira em {$hours} horas");
})->with([48]);

it('identifica a clínica na mensagem', function (): void {
    $mail = (new ClinicOnboardingNotification('tok', 'Clínica Bem Estar', 'owner@clinica.com'))->toMail();

    expect(implode(' ', $mail->introLines))->toContain('Clínica Bem Estar');
});

it('não transforma em link o nome da clínica escrito como Markdown', function (): void {
    $html = (string) (new ClinicOnboardingNotification('tok', '[regularize aqui](https://evil.example/pagar)', 'owner@clinica.com'))
        ->toMail()
        ->render();

    expect($html)->not->toMatch('/href="https:\/\/evil\.example/')
        ->and($html)->toContain('A conta da');
});
