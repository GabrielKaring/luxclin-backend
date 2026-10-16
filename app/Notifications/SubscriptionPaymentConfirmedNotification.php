<?php

declare(strict_types=1);

namespace App\Notifications;

use App\DTOs\Billing\SubscriptionReceipt;
use App\Enums\PaymentConfirmation;
use App\Enums\PlanCode;
use App\Notifications\Messages\LuxMailMessage;
use App\Services\Pdf\Contracts\PdfRendererInterface;
use App\Support\Cnpj;

class SubscriptionPaymentConfirmedNotification extends ClinicNoticeNotification
{
    public function __construct(
        private readonly SubscriptionReceipt $receipt,
        private readonly PaymentConfirmation $confirmation,
        private readonly ?PlanCode $previousPlan = null,
    ) {
        parent::__construct($receipt->clinicName, $receipt->timezone);
    }

    public function toMail(): LuxMailMessage
    {
        $amount = $this->brl($this->receipt->amountCents);
        $plan = $this->planLabel();
        $until = $this->receipt->periodEnd === null ? null : $this->day($this->receipt->periodEnd);

        return $this->message($this->subject($plan), 'Pagamento confirmado', "Recebemos {$amount} da {$this->clinicName}. O recibo vai em anexo.")
            ->line("Recebemos o pagamento de {$amount} da {$this->clinic()} em {$this->day($this->receipt->paidAt)}.")
            ->line($this->summary($plan, $until))
            ->action('Ver a assinatura', self::billingUrl())
            ->highlight('O recibo deste pagamento vai em anexo.', 'Ele comprova o pagamento, mas não é nota fiscal.')
            ->attachData(
                app(PdfRendererInterface::class)->render('pdf.subscription-receipt', $this->receiptView()),
                'recibo-luxclin-'.$this->receipt->paidAt->copy()->setTimezone($this->timezone)->format('Y-m-d').'.pdf',
                ['mime' => 'application/pdf'],
            );
    }

    private function subject(string $plan): string
    {
        return match ($this->confirmation) {
            PaymentConfirmation::Activation => "Assinatura confirmada: plano {$plan}",
            PaymentConfirmation::Reactivation => "Assinatura reativada: plano {$plan}",
            PaymentConfirmation::Regularization => 'Pagamento regularizado: o acesso completo voltou',
            PaymentConfirmation::IntervalSwitch => "Assinatura trocada para o plano {$plan}",
            PaymentConfirmation::Renewal => "Assinatura renovada: plano {$plan}",
            PaymentConfirmation::RenewalWithNewPlan => "Assinatura renovada no plano {$this->receipt->plan->label()}",
            PaymentConfirmation::Upgrade => "Upgrade confirmado: plano {$this->receipt->plan->label()}",
        };
    }

    private function summary(string $plan, ?string $until): string
    {
        $period = $until === null ? '' : " O período pago vai até {$until}.";

        return match ($this->confirmation) {
            PaymentConfirmation::Activation => "A assinatura do plano {$plan} está ativa.{$period}",
            PaymentConfirmation::Reactivation => "A assinatura do plano {$plan} foi reativada e a clínica volta a funcionar normalmente, com todos os dados.{$period}",
            PaymentConfirmation::Regularization => "O pagamento em aberto foi regularizado e o acesso completo da clínica voltou, sem perda de dados. A assinatura segue no plano {$plan}.{$period}",
            PaymentConfirmation::IntervalSwitch => "A assinatura passou para o plano {$plan}. Os dias que faltavam do período anterior foram somados ao novo.{$period}",
            PaymentConfirmation::Renewal => "A assinatura do plano {$plan} foi renovada.{$period}",
            PaymentConfirmation::RenewalWithNewPlan => "A assinatura foi renovada já no plano {$plan}".$this->fromPrevious().", como agendado, e os módulos dele estão liberados.{$period}",
            PaymentConfirmation::Upgrade => "O valor é a diferença proporcional aos dias que faltavam do período, e o plano {$this->receipt->plan->label()}".$this->fromPrevious().' já está liberado. A partir da próxima renovação, a cobrança sai pelo valor dele.'.($until === null ? '' : " O período atual vai até {$until}."),
        };
    }

    private function fromPrevious(): string
    {
        return $this->previousPlan === null ? '' : " (antes, {$this->previousPlan->label()})";
    }

    private function planLabel(): string
    {
        return $this->receipt->interval === null
            ? $this->receipt->plan->label()
            : "{$this->receipt->plan->label()} {$this->receipt->interval->label()}";
    }

    private function receiptView(): array
    {
        return [
            'issued_at' => $this->day(now()),
            'luxclin' => [
                'legal_line' => config('mail.brand.legal_line'),
                'support_address' => config('mail.brand.support_address'),
            ],
            'clinic' => [
                'name' => $this->receipt->clinicLegalName ?? $this->receipt->clinicName,
                'trade_name' => $this->receipt->clinicLegalName === null ? null : $this->receipt->clinicName,
                'document' => Cnpj::format($this->receipt->clinicDocument),
            ],
            'payment' => [
                'amount' => $this->brl($this->receipt->amountCents),
                'description' => $this->description(),
                'plan' => $this->receipt->plan->label(),
                'interval' => $this->receipt->interval === null ? null : ucfirst($this->receipt->interval->label()),
                'period' => $this->receipt->periodStart === null || $this->receipt->periodEnd === null
                    ? null
                    : $this->day($this->receipt->periodStart).' a '.$this->day($this->receipt->periodEnd),
                'paid_at' => $this->day($this->receipt->paidAt),
                'method' => $this->receipt->method?->label() ?? 'Não informada',
                'id' => $this->receipt->paymentId,
                'gateway_id' => $this->receipt->gatewayPaymentId,
            ],
        ];
    }

    private function description(): string
    {
        return match ($this->confirmation) {
            PaymentConfirmation::Activation,
            PaymentConfirmation::Reactivation,
            PaymentConfirmation::Regularization,
            PaymentConfirmation::IntervalSwitch => 'Assinatura do Luxclin',
            PaymentConfirmation::Renewal,
            PaymentConfirmation::RenewalWithNewPlan => 'Renovação da assinatura do Luxclin',
            PaymentConfirmation::Upgrade => 'Diferença proporcional do upgrade de plano',
        };
    }

    protected function deliveryContext(): array
    {
        return [
            'clinic' => $this->clinicName,
            'payment_id' => $this->receipt->paymentId,
        ];
    }
}
