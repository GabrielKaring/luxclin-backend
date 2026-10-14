<?php

declare(strict_types=1);

namespace App\Services\Billing;

use App\DTOs\Billing\BillingNoticeEntry;
use App\DTOs\Billing\SubscriptionReceipt;
use App\Enums\CancellationOrigin;
use App\Enums\ClinicAccessStatus;
use App\Enums\ClinicNotice;
use App\Enums\NoticeDelivery;
use App\Enums\PaymentConfirmation;
use App\Enums\PlanCode;
use App\Enums\SubscriptionSource;
use App\Models\BillingPayment;
use App\Models\BillingPrice;
use App\Models\Clinic;
use App\Models\ClinicNoticeMark;
use App\Models\ClinicSubscription;
use App\Notifications\SubscriptionBlockedNotification;
use App\Notifications\SubscriptionBlockWarningNotification;
use App\Notifications\SubscriptionCanceledNotification;
use App\Notifications\SubscriptionCancellationScheduledNotification;
use App\Notifications\SubscriptionDowngradedNotification;
use App\Notifications\SubscriptionGraceReminderNotification;
use App\Notifications\SubscriptionPaymentConfirmedNotification;
use App\Notifications\SubscriptionPaymentFailedNotification;
use App\Notifications\SubscriptionSuspendedNotification;
use App\Repositories\Contracts\ClinicRepositoryInterface;
use App\Services\Clinic\ClinicAccess;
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
        $this->event($subscription->clinic_id, ClinicNotice::PaymentFailed, $this->cycleOf($subscription));
    }

    public function cancellationScheduled(ClinicSubscription $subscription): void
    {
        $this->event($subscription->clinic_id, ClinicNotice::CancellationScheduled, $this->cycleOf($subscription));
    }

    // Cancelamento pelo gateway e reembolso: o fim do período do cancelamento pelo owner é da rotina. Se o
    // acesso completo segue é decidido agora, não quando o e-mail é montado.
    public function canceled(ClinicSubscription $subscription, ?CancellationOrigin $origin = null): void
    {
        $this->event($subscription->clinic_id, ClinicNotice::CancellationEffective, $this->cycleOf($subscription), [
            'origin' => ($origin ?? $this->cancellationOrigin($subscription))->value,
            'still_paid' => $subscription->current_period_end?->isFuture() === true,
        ]);
    }

    public function chargedBack(ClinicSubscription $subscription): void
    {
        $this->event($subscription->clinic_id, ClinicNotice::Suspended, $this->cycleOf($subscription));
    }

    public function downgraded(ClinicSubscription $subscription, PlanCode $from): void
    {
        $this->event($subscription->clinic_id, ClinicNotice::DowngradeApplied, $this->cycleOf($subscription), [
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
                $this->notices->retry($pending, fn (array $payload): Closure => $this->eventComposer($pending->notice, $pending->cycle_key, $payload)),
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

        $notice = $this->dueNotice($clinic, $subscription, $this->access->accessWith($clinic, $subscription), $now);
        $cycle = $this->cycleOf($subscription);

        if ($notice === null || $this->notices->marked($clinicId, $notice, $cycle)) {
            return null;
        }

        $delivery = $this->notices->send($clinicId, $notice, $cycle, fn (Clinic $locked): ?Notification => $this->dueNotification($locked, $notice, $cycle, $now));

        return $delivery === NoticeDelivery::Skipped ? null : new BillingNoticeEntry($clinicId, $notice, $delivery);
    }

    private function dueNotice(Clinic $clinic, ClinicSubscription $subscription, ClinicAccess $access, CarbonInterface $now): ?ClinicNotice
    {
        if ($subscription->source !== SubscriptionSource::Gateway || $access->currentPeriodEnd === null) {
            return null;
        }

        $today = $this->localDay($clinic, $now);
        $warnsBlock = $access->blockedAt !== null
            && $today->greaterThanOrEqualTo($this->localDay($clinic, $access->blockedAt)->subDays((int) config('billing.notices.block_warning_days')));

        return match ($access->status) {
            ClinicAccessStatus::Trial, ClinicAccessStatus::TrialExpired, ClinicAccessStatus::Active => null,
            ClinicAccessStatus::PastDue => $today->greaterThanOrEqualTo($this->localDay($clinic, $access->currentPeriodEnd)->addDays((int) config('billing.notices.grace_reminder_days')))
                ? ClinicNotice::GraceReminder
                : null,
            ClinicAccessStatus::Suspended => $warnsBlock ? ClinicNotice::BlockWarning : ClinicNotice::Suspended,
            ClinicAccessStatus::Canceled => $warnsBlock ? ClinicNotice::BlockWarning : ClinicNotice::CancellationEffective,
            ClinicAccessStatus::Blocked => ClinicNotice::Blocked,
        };
    }

    private function localDay(Clinic $clinic, CarbonInterface $at): CarbonInterface
    {
        return $at->copy()->setTimezone($clinic->timezone)->startOfDay();
    }

    private function dueNotification(Clinic $clinic, ClinicNotice $notice, string $cycle, CarbonInterface $now): ?Notification
    {
        $subscription = $this->access->subscriptionOf($clinic);

        if ($subscription === null || $this->cycleOf($subscription) !== $cycle) {
            return null;
        }

        $access = $this->access->accessWith($clinic, $subscription);

        if ($this->dueNotice($clinic, $subscription, $access, $now) !== $notice) {
            return null;
        }

        return match ($notice) {
            ClinicNotice::GraceReminder => new SubscriptionGraceReminderNotification(
                $clinic->name,
                $clinic->timezone,
                (int) $subscription->amount_cents,
                $access->graceEndsAt,
                $access->blockedAt,
            ),
            ClinicNotice::Suspended => $this->suspendedNotification($clinic, $access, false),
            ClinicNotice::BlockWarning => new SubscriptionBlockWarningNotification(
                $clinic->name,
                $clinic->timezone,
                $access->blockedAt,
                $access->status === ClinicAccessStatus::Canceled,
            ),
            ClinicNotice::Blocked => new SubscriptionBlockedNotification($clinic->name, $clinic->timezone),
            ClinicNotice::CancellationEffective => $this->canceledNotification(
                $clinic,
                $subscription,
                $access,
                $this->cancellationOrigin($subscription),
                $subscription->current_period_end?->greaterThan($now) === true,
            ),
            ClinicNotice::PaymentConfirmed,
            ClinicNotice::PaymentFailed,
            ClinicNotice::CancellationScheduled,
            ClinicNotice::DowngradeApplied,
            ClinicNotice::TrialEnding,
            ClinicNotice::TrialEnded => null,
        };
    }

    // O mesmo aviso de evento no envio e na nova tentativa, montado só do que o evento guardou e do estado
    // atual da clínica.
    private function eventComposer(ClinicNotice $notice, string $cycle, array $payload): Closure
    {
        return match ($notice) {
            ClinicNotice::PaymentConfirmed => fn (Clinic $clinic): ?Notification => $this->unlessBlocked(
                $this->access->accessOf($clinic),
                new SubscriptionPaymentConfirmedNotification(
                    SubscriptionReceipt::fromArray($payload['receipt']),
                    PaymentConfirmation::from($payload['confirmation']),
                    isset($payload['previous_plan']) ? PlanCode::from($payload['previous_plan']) : null,
                ),
            ),
            ClinicNotice::PaymentFailed => $this->inCycle($cycle, fn (Clinic $clinic, ClinicSubscription $current, ClinicAccess $access): Notification => new SubscriptionPaymentFailedNotification(
                $clinic->name,
                $clinic->timezone,
                (int) $current->amount_cents,
                $access->graceEndsAt,
            )),
            ClinicNotice::CancellationScheduled => $this->inCycle($cycle, fn (Clinic $clinic, ClinicSubscription $current, ClinicAccess $access): Notification => new SubscriptionCancellationScheduledNotification(
                $clinic->name,
                $clinic->timezone,
                $this->access->canceledWithinPeriod($current) ? $current->current_period_end : null,
                $access->blockedAt,
            )),
            ClinicNotice::CancellationEffective => $this->inCycle($cycle, fn (Clinic $clinic, ClinicSubscription $current, ClinicAccess $access): ?Notification => $this->canceledNotification(
                $clinic,
                $current,
                $access,
                CancellationOrigin::from($payload['origin']),
                (bool) $payload['still_paid'],
            )),
            ClinicNotice::Suspended => $this->inCycle($cycle, fn (Clinic $clinic, ClinicSubscription $current, ClinicAccess $access): ?Notification => $this->suspendedNotification($clinic, $access, true)),
            ClinicNotice::DowngradeApplied => $this->inCycle($cycle, fn (Clinic $clinic, ClinicSubscription $current): Notification => $this->downgradedNotification(
                $clinic,
                $current,
                PlanCode::from($payload['from']),
            )),
            ClinicNotice::GraceReminder,
            ClinicNotice::BlockWarning,
            ClinicNotice::Blocked,
            ClinicNotice::TrialEnding,
            ClinicNotice::TrialEnded => fn (): ?Notification => null,
        };
    }

    private function downgradedNotification(Clinic $clinic, ClinicSubscription $subscription, PlanCode $from): Notification
    {
        return new SubscriptionDowngradedNotification(
            $clinic->name,
            $clinic->timezone,
            $from,
            $subscription->plan,
            $subscription->interval,
            $subscription->amount_cents,
            $from->modulesLostTo($subscription->plan),
        );
    }

    private function suspendedNotification(Clinic $clinic, ClinicAccess $access, bool $chargedBack): ?Notification
    {
        if ($access->blockedAt === null) {
            return null;
        }

        return new SubscriptionSuspendedNotification($clinic->name, $clinic->timezone, $access->blockedAt, $chargedBack);
    }

    // O cancelamento depois do fim do período (ou pelo gateway, por falta de pagamento) segue a régua do atraso.
    private function canceledNotification(Clinic $clinic, ClinicSubscription $subscription, ClinicAccess $access, CancellationOrigin $origin, bool $stillPaid): ?Notification
    {
        if (! $this->access->canceledWithinPeriod($subscription) || $subscription->current_period_end === null || $access->blockedAt === null) {
            return null;
        }

        return new SubscriptionCanceledNotification(
            $clinic->name,
            $clinic->timezone,
            $origin,
            $subscription->current_period_end,
            $access->blockedAt,
            $stillPaid,
        );
    }

    private function cancellationOrigin(ClinicSubscription $subscription): CancellationOrigin
    {
        return $subscription->canceled_by_user_id === null ? CancellationOrigin::Gateway : CancellationOrigin::Owner;
    }

    private function event(string $clinicId, ClinicNotice $notice, string $cycle, array $payload = []): void
    {
        $this->notices->sendAfterCommit($clinicId, $notice, $cycle, $payload, $this->eventComposer($notice, $cycle, $payload));
    }

    // O aviso de evento vale para a assinatura e o período em que o evento aconteceu: trocados antes do envio, não sai.
    private function inCycle(string $cycle, Closure $compose): Closure
    {
        return function (Clinic $clinic) use ($cycle, $compose): ?Notification {
            $current = $this->access->subscriptionOf($clinic);

            if ($current === null || $this->cycleOf($current) !== $cycle) {
                return null;
            }

            $access = $this->access->accessWith($clinic, $current);

            return $this->unlessBlocked($access, $compose($clinic, $current, $access));
        };
    }

    private function unlessBlocked(ClinicAccess $access, ?Notification $notification): ?Notification
    {
        return $access->status === ClinicAccessStatus::Blocked ? null : $notification;
    }

    private function cycleOf(ClinicSubscription $subscription): string
    {
        return $subscription->id.':'.($subscription->current_period_end?->getTimestamp() ?? 'open');
    }
}
