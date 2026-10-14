<?php

declare(strict_types=1);

namespace App\Services\Billing;

use App\DTOs\Billing\SubscriptionReceipt;
use App\Enums\CancellationOrigin;
use App\Enums\ClinicAccessStatus;
use App\Enums\ClinicNotice;
use App\Enums\PaymentConfirmation;
use App\Enums\PlanCode;
use App\Models\Clinic;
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
use App\Services\Clinic\ClinicAccess;
use App\Services\Clinic\ClinicAccessService;
use Carbon\CarbonInterface;
use Closure;
use Illuminate\Notifications\Notification;

// Monta os e-mails da régua com a clínica travada; com ela bloqueada, só o aviso do bloqueio sai.
class BillingNoticeComposer
{
    public function __construct(
        private readonly ClinicAccessService $access,
        private readonly BillingNoticeSchedule $schedule,
    ) {}

    public function dueNotification(Clinic $clinic, ClinicNotice $notice, string $cycle, CarbonInterface $now): ?Notification
    {
        $subscription = $this->access->subscriptionOf($clinic);

        if ($subscription === null || $this->cycleOf($subscription) !== $cycle) {
            return null;
        }

        $access = $this->access->accessWith($clinic, $subscription);

        if ($this->schedule->dueNotice($clinic, $subscription, $access, $now) !== $notice) {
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
    public function eventComposer(ClinicNotice $notice, string $cycle, array $payload): Closure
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

    public function cancellationOrigin(ClinicSubscription $subscription): CancellationOrigin
    {
        return $subscription->canceled_by_user_id === null ? CancellationOrigin::Gateway : CancellationOrigin::Owner;
    }

    public function cycleOf(ClinicSubscription $subscription): string
    {
        return $subscription->id.':'.($subscription->current_period_end?->getTimestamp() ?? 'open');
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
}
