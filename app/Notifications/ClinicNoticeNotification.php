<?php

declare(strict_types=1);

namespace App\Notifications;

use App\Notifications\Concerns\LogsDeliveryFailure;
use App\Notifications\Messages\LuxMailMessage;
use App\Support\MailMarkdown;
use App\Support\Money;
use Carbon\CarbonInterface;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Notification;

abstract class ClinicNoticeNotification extends Notification implements ShouldQueue
{
    use LogsDeliveryFailure, Queueable;

    public function __construct(
        protected readonly string $clinicName,
        protected readonly string $timezone,
    ) {}

    public static function billingUrl(): string
    {
        return rtrim(config('app.frontend_url'), '/').'/billing';
    }

    public static function plansUrl(): string
    {
        return rtrim(config('app.frontend_url'), '/').'/billing/plans';
    }

    public function via(): array
    {
        return ['mail'];
    }

    abstract public function toMail(): LuxMailMessage;

    protected function clinic(): string
    {
        return MailMarkdown::escape($this->clinicName);
    }

    protected function day(CarbonInterface $at): string
    {
        return $at->copy()->setTimezone($this->timezone)->format('d/m/Y');
    }

    protected function brl(int $cents): string
    {
        return Money::brl($cents / 100);
    }

    protected function message(string $subject, string $eyebrow, string $preheader): LuxMailMessage
    {
        return (new LuxMailMessage)
            ->subject($subject)
            ->eyebrow($eyebrow)
            ->preheader($preheader)
            ->greeting('Olá!')
            ->salutation('Equipe Luxclin');
    }

    protected function deliveryContext(): array
    {
        return [
            'clinic' => $this->clinicName,
        ];
    }
}
