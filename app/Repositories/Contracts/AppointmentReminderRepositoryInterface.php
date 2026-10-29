<?php

declare(strict_types=1);

namespace App\Repositories\Contracts;

use App\Enums\AppointmentReminderReason;
use App\Enums\AppointmentReminderStatus;
use App\Models\AppointmentReminder;
use Carbon\CarbonInterface;

interface AppointmentReminderRepositoryInterface
{
    /**
     * @return string|null o id da marca criada, ou null quando o atendimento já tinha marca
     */
    public function createUnlessExists(string $clinicId, string $appointmentId, AppointmentReminderStatus $status, ?AppointmentReminderReason $reason = null): ?string;

    public function find(string $id): ?AppointmentReminder;

    public function findByToken(string $token): ?AppointmentReminder;

    public function storeToken(AppointmentReminder $reminder, ?string $token): void;

    public function markSent(AppointmentReminder $reminder, CarbonInterface $at): void;

    public function markNotSent(AppointmentReminder $reminder, AppointmentReminderReason $reason): void;

    public function delete(string $id): void;
}
