<?php

declare(strict_types=1);

namespace App\Notifications;

use App\Notifications\Concerns\LogsDeliveryFailure;
use App\Notifications\Messages\LuxMailMessage;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Notification;

/**
 * Resposta, por e-mail, ao cadastro público feito com um endereço que já tem conta.
 */
class ClinicRegistrationAccountExistsNotification extends Notification implements ShouldBeEncrypted, ShouldQueue
{
    use LogsDeliveryFailure, Queueable;

    public function __construct(
        private readonly string $recipient,
    ) {}

    public static function loginUrl(): string
    {
        return TrialDeletionWarningNotification::loginUrl();
    }

    public static function passwordRecoveryUrl(): string
    {
        return PasswordChangedNotification::recoveryUrl();
    }

    public function via(): array
    {
        return ['mail'];
    }

    public function toMail(): LuxMailMessage
    {
        return (new LuxMailMessage)
            ->subject('Este e-mail já tem conta no Luxclin')
            ->eyebrow('Cadastro de clínica')
            ->preheader('Recebemos um cadastro de clínica com um endereço que já tem conta no Luxclin.')
            ->greeting('Olá!')
            ->line('Recebemos um pedido para cadastrar uma clínica no Luxclin com este endereço de e-mail. Como ele já está vinculado a uma conta, nenhum cadastro novo foi criado.')
            ->line('Se você já usa o Luxclin, entre pelo botão abaixo. Se não lembra a senha, use [Esqueci a senha]('.self::passwordRecoveryUrl().'). Se a sua conta foi desativada, fale com o responsável pela clínica.')
            ->action('Entrar no Luxclin', self::loginUrl())
            ->highlight(
                'Quer cadastrar uma clínica nova? Faça o cadastro com outro endereço de e-mail.',
                'Se não foi você quem pediu o cadastro, ignore este e-mail: nada mudou na sua conta.',
            )
            ->salutation('Equipe Luxclin');
    }

    protected function deliveryContext(): array
    {
        return [
            'recipient' => $this->recipient,
        ];
    }
}
