<?php

declare(strict_types=1);

namespace App\Notifications;

use App\Notifications\Concerns\LogsDeliveryFailure;
use App\Notifications\Messages\LuxMailMessage;
use App\Support\MailMarkdown;
use Carbon\CarbonInterface;
use Illuminate\Notifications\Notification;
use Symfony\Component\Mime\Email;

class AppointmentReminderNotification extends Notification
{
    use LogsDeliveryFailure;

    public function __construct(
        private readonly string $clinicName,
        private readonly string $timezone,
        private readonly CarbonInterface $startsAt,
        private readonly ?string $confirmationToken,
        private readonly ?string $clinicReplyTo,
    ) {}

    public static function confirmationUrlFor(string $token): string
    {
        return rtrim(config('app.frontend_url'), '/').'/confirm-appointment?token='.urlencode($token);
    }

    public function via(): array
    {
        return ['mail'];
    }

    public function toMail(): LuxMailMessage
    {
        $local = $this->startsAt->copy()->setTimezone($this->timezone);
        $time = $local->format('H\hi');
        $clinic = MailMarkdown::escape($this->clinicName);

        $message = (new LuxMailMessage)
            ->subject("Lembrete: seu horário amanhã às {$time} na {$this->clinicName}")
            ->eyebrow('Lembrete de horário')
            ->preheader("Seu horário na {$this->clinicName} é amanhã às {$time}.")
            ->greeting('Olá!')
            ->line("Seu horário é amanhã, {$local->format('d/m/Y')}, às {$time}, na {$clinic}.")
            ->clinicFooter($this->clinicName)
            ->salutation("Equipe {$clinic}");

        if ($this->clinicReplyTo !== null) {
            $message->withSymfonyMessage(fn (Email $email) => $email->replyTo($this->clinicReplyTo));
        }

        if ($this->confirmationToken === null) {
            return $message->line('Se não puder comparecer, avise a clínica.');
        }

        return $message
            ->line('Confirme sua presença com um clique. Se não puder comparecer, avise a clínica.')
            ->action('Confirmar presença', self::confirmationUrlFor($this->confirmationToken));
    }

    protected function deliveryContext(): array
    {
        return [
            'clinic' => $this->clinicName,
        ];
    }
}
