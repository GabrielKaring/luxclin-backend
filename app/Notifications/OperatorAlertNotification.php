<?php

declare(strict_types=1);

namespace App\Notifications;

use App\Enums\OperatorAlertType;
use App\Notifications\Concerns\LogsDeliveryFailure;
use App\Notifications\Messages\LuxMailMessage;
use App\Support\MailMarkdown;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Notification;

class OperatorAlertNotification extends Notification implements ShouldBeEncrypted, ShouldQueue
{
    use LogsDeliveryFailure, Queueable;

    /**
     * @param  array<string, string|int|null>  $context
     */
    public function __construct(
        private readonly OperatorAlertType $type,
        private readonly string $description,
        private readonly array $context,
    ) {}

    public function via(): array
    {
        return ['mail'];
    }

    public function toMail(): LuxMailMessage
    {
        $message = (new LuxMailMessage)
            ->subject("[Luxclin] {$this->type->title()}")
            ->eyebrow('Alerta ao operador')
            ->preheader($this->description)
            ->greeting('Olá!')
            ->line(MailMarkdown::escape($this->description));

        foreach ($this->context as $key => $value) {
            $message->line("{$key}: ".($value === null ? '—' : MailMarkdown::escape((string) $value)));
        }

        return $message->salutation('Luxclin');
    }

    protected function deliveryContext(): array
    {
        return [
            'alert' => $this->type->value,
        ];
    }
}
