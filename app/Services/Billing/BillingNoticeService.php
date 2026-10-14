<?php

declare(strict_types=1);

namespace App\Services\Billing;

use App\DTOs\Billing\BillingNoticeEntry;
use App\DTOs\Billing\SubscriptionReceipt;
use App\Enums\CancellationOrigin;
use App\Enums\ClinicNotice;
use App\Enums\NoticeDelivery;
use App\Enums\PaymentConfirmation;
use App\Enums\PlanCode;
use App\Models\BillingPayment;
use App\Models\BillingPrice;
use App\Models\Clinic;
use App\Models\ClinicNoticeMark;
use App\Models\ClinicSubscription;
use App\Repositories\Contracts\ClinicRepositoryInterface;
use App\Services\Clinic\ClinicAccessService;
use App\Services\Clinic\ClinicNoticeService;
use Carbon\CarbonInterface;
use Closure;
use Illuminate\Notifications\Notification;

// Os avisos da régua de cobrança aos owners. Os de evento saem depois do commit de quem os provoca, e o que
// não sai a rotina diária tenta de novo, remontado do que o evento guardou; os de prazo saem pela rotina,
// com os dias contados no fuso da clínica. Cada um é decidido de novo com a clínica travada, e com ela
// bloqueada só o aviso do bloqueio sai.
class BillingNoticeService
{
    public function __construct(
        private readonly ClinicNoticeService $notices,
        private readonly ClinicAccessService $access,
        private readonly ClinicRepositoryInterface $clinics,
        private readonly BillingNoticeSchedule $schedule,
        private readonly BillingNoticeComposer $composer,
    ) {}

    public function paymentConfirmed(Clinic $clinic, BillingPayment $payment, BillingPrice $price, PaymentConfirmation $confirmation, ?CarbonInterface $periodStart, ?CarbonInterface $periodEnd, ?PlanCode $previousPlan = null): void
    {
        $receipt = new SubscriptionReceipt(
            $payment->id,
            $payment->gateway_payment_id,
            $clinic->name,
            $clinic->legal_name,
            $clinic->document,
            $clinic->timezone,
            $payment->amount_cents,
            $price->plan,
            $price->interval,
            $periodStart,
            $periodEnd,
            $payment->paid_at,
            $payment->method,
        );

        $this->event($clinic->id, ClinicNotice::PaymentConfirmed, $payment->id, [
            'receipt' => $receipt->toArray(),
            'confirmation' => $confirmation->value,
            'previous_plan' => $previousPlan?->value,
        ]);
    }

    public function paymentFailed(ClinicSubscription $subscription): void
    {
        $this->event($subscription->clinic_id, ClinicNotice::PaymentFailed, $this->composer->cycleOf($subscription));
    }

    public function cancellationScheduled(ClinicSubscription $subscription): void
    {
        $this->event($subscription->clinic_id, ClinicNotice::CancellationScheduled, $this->composer->cycleOf($subscription));
    }

    // Cancelamento pelo gateway e reembolso: o fim do período do cancelamento pelo owner é da rotina. Se o
    // acesso completo segue é decidido agora, não quando o e-mail é montado.
    public function canceled(ClinicSubscription $subscription, ?CancellationOrigin $origin = null): void
    {
        $this->event($subscription->clinic_id, ClinicNotice::CancellationEffective, $this->composer->cycleOf($subscription), [
            'origin' => ($origin ?? $this->composer->cancellationOrigin($subscription))->value,
            'still_paid' => $subscription->current_period_end?->isFuture() === true,
        ]);
    }

    public function chargedBack(ClinicSubscription $subscription): void
    {
        $this->event($subscription->clinic_id, ClinicNotice::Suspended, $this->composer->cycleOf($subscription));
    }

    public function downgraded(ClinicSubscription $subscription, PlanCode $from): void
    {
        $this->event($subscription->clinic_id, ClinicNotice::DowngradeApplied, $this->composer->cycleOf($subscription), [
            'from' => $from->value,
        ]);
    }

    /**
     * @return list<BillingNoticeEntry>
     */
    public function retryPending(CarbonInterface $now): array
    {
        return $this->notices->pendingRetries($now)
            ->map(fn (ClinicNoticeMark $pending): BillingNoticeEntry => new BillingNoticeEntry(
                $pending->clinic_id,
                $pending->notice,
                $this->notices->retry($pending, fn (array $payload): Closure => $this->composer->eventComposer($pending->notice, $pending->cycle_key, $payload)),
            ))
            ->values()
            ->all();
    }

    // O aviso de prazo mais adiantado da régua: se a rotina parou e passou de um, o anterior não sai mais.
    public function sendDue(string $clinicId, CarbonInterface $now): ?BillingNoticeEntry
    {
        $clinic = $this->clinics->find($clinicId);
        $subscription = $clinic === null ? null : $this->access->subscriptionOf($clinic);

        if ($subscription === null) {
            return null;
        }

        $notice = $this->schedule->dueNotice($clinic, $subscription, $this->access->accessWith($clinic, $subscription), $now);
        $cycle = $this->composer->cycleOf($subscription);

        if ($notice === null || $this->notices->marked($clinicId, $notice, $cycle)) {
            return null;
        }

        $delivery = $this->notices->send($clinicId, $notice, $cycle, fn (Clinic $locked): ?Notification => $this->composer->dueNotification($locked, $notice, $cycle, $now));

        return $delivery === NoticeDelivery::Skipped ? null : new BillingNoticeEntry($clinicId, $notice, $delivery);
    }

    private function event(string $clinicId, ClinicNotice $notice, string $cycle, array $payload = []): void
    {
        $this->notices->sendAfterCommit($clinicId, $notice, $cycle, $payload, $this->composer->eventComposer($notice, $cycle, $payload));
    }
}
