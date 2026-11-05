<?php

declare(strict_types=1);

namespace App\Notifications;

use App\Enums\InvitationContext;
use App\Notifications\Concerns\LogsDeliveryFailure;
use App\Notifications\Messages\LuxMailMessage;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Notification;

class LoginLockedNotification extends Notification implements ShouldBeEncrypted, ShouldQueue
{
    use LogsDeliveryFailure, Queueable;

    public function __construct(
        private readonly string $token,
        private readonly string $recipient,
    ) {}

    /**
     * O link leva à mesma tela de redefinição: destravar a conta é definir senha nova.
     */
    public static function urlFor(string $token): string
    {
        return PasswordResetNotification::urlFor($token);
    }

    public function via(): array
    {
        return ['mail'];
    }

    /**
     * Quem recebe este e-mail não pediu nada, então ele precisa dizer o que aconteceu antes
     * de pedir uma ação — e deixar claro que a senha atual já não serve para entrar.
     */
    public function toMail(): LuxMailMessage
    {
        $minutes = InvitationContext::LOGIN_LOCK->expiresInMinutes();

        return (new LuxMailMessage)
            ->subject('Sua conta do Luxclin foi travada')
            ->eyebrow('Alerta de segurança')
            ->preheader('Sua conta foi travada por tentativas de acesso com senha incorreta.')
            ->greeting('Olá!')
            ->line('Detectamos muitas tentativas de acesso à sua conta com senha incorreta e, por segurança, travamos o acesso.')
            ->line('Para voltar a entrar, defina uma nova senha pelo botão abaixo. A senha anterior não vale mais.')
            ->action('Definir nova senha', self::urlFor($this->token))
            ->highlight(
                "O link expira em {$minutes} minutos e vale uma única vez.",
                'Se não foi você que tentou entrar, defina a nova senha mesmo assim — alguém conhece o seu e-mail e está tentando adivinhar a senha.',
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
