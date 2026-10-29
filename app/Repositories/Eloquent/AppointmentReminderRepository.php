<?php

declare(strict_types=1);

namespace App\Repositories\Eloquent;

use App\Enums\AppointmentReminderReason;
use App\Enums\AppointmentReminderStatus;
use App\Models\AppointmentReminder;
use App\Repositories\Contracts\AppointmentReminderRepositoryInterface;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;

class AppointmentReminderRepository implements AppointmentReminderRepositoryInterface
{
    public function createUnlessExists(string $clinicId, string $appointmentId, AppointmentReminderStatus $status, ?AppointmentReminderReason $reason = null): ?string
    {
        $id = (string) Str::uuid7();
        $now = now();

        $inserted = $this->unscoped()->insertOrIgnore([
            'id' => $id,
            'clinic_id' => $clinicId,
            'appointment_id' => $appointmentId,
            'status' => $status->value,
            'reason' => $reason?->value,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        return $inserted > 0 ? $id : null;
    }

    public function find(string $id): ?AppointmentReminder
    {
        return $this->unscoped()->find($id);
    }

    public function findByToken(string $token): ?AppointmentReminder
    {
        return $this->unscoped()->where('token_hash', hash('sha256', $token))->first();
    }

    public function storeToken(AppointmentReminder $reminder, ?string $token): void
    {
        $reminder->update(['token_hash' => $token === null ? null : hash('sha256', $token)]);
    }

    public function markSent(AppointmentReminder $reminder, CarbonInterface $at): void
    {
        $reminder->update([
            'status' => AppointmentReminderStatus::Sent,
            'reason' => null,
            'sent_at' => $at,
        ]);
    }

    // Só a marca ainda enfileirada: a que já saiu não volta a "não enviado".
    public function markNotSent(AppointmentReminder $reminder, AppointmentReminderReason $reason): void
    {
        $this->unscoped()
            ->whereKey($reminder->id)
            ->where('status', AppointmentReminderStatus::Queued)
            ->update([
                'status' => AppointmentReminderStatus::NotSent,
                'reason' => $reason,
                'token_hash' => null,
                'updated_at' => now(),
            ]);
    }

    public function delete(string $id): void
    {
        $this->unscoped()->whereKey($id)->delete();
    }

    private function unscoped(): Builder
    {
        return AppointmentReminder::query()->withoutGlobalScope('tenant');
    }
}
