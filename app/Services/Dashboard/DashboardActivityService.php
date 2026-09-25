<?php

declare(strict_types=1);

namespace App\Services\Dashboard;

use App\DTOs\Dashboard\AppointmentActivityEntry;
use App\Enums\ActivityActorKind;
use App\Enums\AppointmentActivity;
use App\Enums\AppointmentStatus;
use App\Models\User;
use App\Repositories\Contracts\AppointmentActivityRepositoryInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use LogicException;
use Spatie\Activitylog\Models\Activity;

class DashboardActivityService
{
    public const DEFAULT_LIMIT = 10;

    private const WINDOW_DAYS = 7;

    private const CLIENT_ROLE = 'client';

    public function __construct(
        private readonly AppointmentActivityRepositoryInterface $activities,
    ) {}

    /**
     * @return Collection<int, AppointmentActivityEntry>
     */
    public function recent(User $actor, ?int $limit = null): Collection
    {
        return $this->activities
            ->recentForClinic(
                $actor->clinic_id,
                Carbon::now()->subDays(self::WINDOW_DAYS),
                $limit ?? self::DEFAULT_LIMIT,
                AppointmentActivity::statusValuesInFeed(),
            )
            ->map(fn (Activity $activity): AppointmentActivityEntry => $this->entry($activity))
            ->values();
    }

    private function entry(Activity $activity): AppointmentActivityEntry
    {
        $causer = $activity->causer;

        return new AppointmentActivityEntry(
            id: $activity->id,
            occurredAt: $activity->created_at,
            actorKind: $this->actorKind($causer),
            actorName: $causer?->name,
            action: $this->action($activity),
            appointmentId: $activity->subject_id,
            appointmentStartsAt: $activity->appointment_starts_at,
            clientName: $activity->client_name,
            procedureName: $activity->procedure_name,
        );
    }

    private function actorKind(?User $causer): ActivityActorKind
    {
        if ($causer === null) {
            return ActivityActorKind::System;
        }

        return $causer->hasRole(self::CLIENT_ROLE) ? ActivityActorKind::Client : ActivityActorKind::Staff;
    }

    /**
     * Quando status e horário mudam juntos, vale o status — a menos que ele
     * volte para pendente, que é o efeito do próprio reagendamento.
     */
    private function action(Activity $activity): AppointmentActivity
    {
        if ($activity->event === 'created') {
            return AppointmentActivity::Created;
        }

        $attributes = $activity->properties->get('attributes');
        $status = $attributes['status'] ?? null;

        $statusAction = $status === null ? null : AppointmentActivity::fromStatus(AppointmentStatus::from($status));

        if ($statusAction !== null) {
            return $statusAction;
        }

        if (array_key_exists('starts_at', $attributes)) {
            return AppointmentActivity::Rescheduled;
        }

        throw new LogicException('Edição fora do feed chegou do repositório.');
    }
}
