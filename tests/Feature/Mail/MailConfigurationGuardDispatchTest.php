<?php

declare(strict_types=1);

use App\Exceptions\MailConfigurationException;
use App\Models\Clinic;
use App\Models\User;
use App\Notifications\PasswordChangedNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\Notification as BaseNotification;
use Illuminate\Support\Facades\Notification;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Tests\Support\FailingMailTransport;

uses(RefreshDatabase::class);

function withUndeliverableMailConfiguration(): void
{
    app('mail.manager')->extend(
        'undeliverable',
        fn (array $config): TransportInterface => new FailingMailTransport('não deveria ser chamado')
    );

    config([
        'mail.default' => 'undeliverable',
        'mail.mailers.undeliverable' => ['transport' => 'undeliverable'],
        'app.frontend_url' => 'http://localhost:3000',
    ]);

    app('mail.manager')->forgetMailers();
}

function mailedUser(): User
{
    $clinic = Clinic::factory()->create();

    return User::factory()->create(['clinic_id' => $clinic->id]);
}

it('recusa o despacho e propaga a falha de configuração para notificação que usa o canal de e-mail', function (): void {
    withUndeliverableMailConfiguration();
    $user = mailedUser();

    expect(fn () => $user->notify(new PasswordChangedNotification($user->email)))
        ->toThrow(MailConfigurationException::class);
});

it('não afeta notificação que não usa o canal de e-mail, sob a mesma configuração inválida', function (): void {
    withUndeliverableMailConfiguration();
    Notification::fake();
    $user = mailedUser();

    $semEmail = new class extends BaseNotification
    {
        /** @return list<string> */
        public function via(): array
        {
            return ['database'];
        }
    };

    expect($user->notify($semEmail))->toBeTrue();

    Notification::assertSentTo($user, $semEmail::class);
});

it('responde com 500 e code MAIL_CONFIGURATION_ERROR quando a rota despacha e-mail sob configuração inválida', function (): void {
    withUndeliverableMailConfiguration();
    $user = mailedUser();

    $response = $this->postJson('/api/v1/auth/forgot-password', ['email' => $user->email]);

    $response->assertStatus(500)
        ->assertJsonPath('code', 'MAIL_CONFIGURATION_ERROR')
        ->assertJsonPath('error', true);
});
