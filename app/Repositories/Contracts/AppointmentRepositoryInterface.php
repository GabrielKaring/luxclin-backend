<?php

declare(strict_types=1);

namespace App\Repositories\Contracts;

use App\DTOs\Portal\ClientAppointmentFilters;
use App\Enums\AppointmentStatus;
use App\Models\Appointment;
use Carbon\CarbonInterface;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;

interface AppointmentRepositoryInterface
{
    public function firstOverlap(
        string $clinicId,
        string $column,
        string $resourceId,
        CarbonInterface $startsAt,
        CarbonInterface $endsAt,
        bool $lock = false,
        ?string $ignoreId = null,
    ): ?Appointment;

    public function firstEquipmentOverlap(
        string $clinicId,
        array $equipmentIds,
        CarbonInterface $startsAt,
        CarbonInterface $endsAt,
        bool $lock = false,
        ?string $ignoreId = null,
    ): ?Appointment;

    public function create(array $data, array $equipmentIds = []): Appointment;

    public function listForRange(string $clinicId, CarbonInterface $from, CarbonInterface $to, ?string $professionalId = null): Collection;

    public function findForClinic(string $clinicId, string $id, bool $lock = false): ?Appointment;

    public function findForClinicIgnoringViewer(string $clinicId, string $id, bool $lock = false): ?Appointment;

    public function findForClientForUpdate(string $clientId, string $id): ?Appointment;

    public function listForClient(string $clientId, ClientAppointmentFilters $filters): LengthAwarePaginator;

    public function update(Appointment $appointment, array $data, ?array $equipmentIds = null): Appointment;

    public function refreshEquipmentReservation(Appointment $appointment): void;

    public function activeBetween(string $clinicId, CarbonInterface $from, CarbonInterface $to): Collection;

    public function openStartingAfter(string $clinicId, CarbonInterface $moment): Collection;

    public function pendingStartingBetween(string $clinicId, CarbonInterface $from, CarbonInterface $to): Collection;

    public function lockStillOpen(string $clinicId, array $ids): Collection;

    public function openInRoomOverlapping(string $clinicId, string $roomId, CarbonInterface $from, CarbonInterface $to, CarbonInterface $moment): Collection;

    public function upcomingOpenForProfessional(string $clinicId, string $professionalId, CarbonInterface $moment, int $limit): Collection;

    public function inProgressEndedBefore(string $clinicId, CarbonInterface $endedBefore, ?string $professionalId, int $limit): Collection;

    public function countInProgressEndedBefore(string $clinicId, CarbonInterface $endedBefore, ?string $professionalId): int;

    public function openForProfessionalStartingAfter(string $clinicId, string $professionalId, CarbonInterface $moment): Collection;

    public function hasOpenForClientStartingAfter(string $clinicId, string $clientId, CarbonInterface $moment): bool;

    public function countOpenForProfessionalOverlapping(string $clinicId, string $professionalId, CarbonInterface $from, CarbonInterface $to): int;

    public function sumCompletedPriceBetween(string $clinicId, CarbonInterface $from, CarbonInterface $until, ?string $professionalId = null): float;

    public function completedBetween(string $clinicId, CarbonInterface $from, CarbonInterface $until, ?string $professionalId = null): Collection;

    public function sumCompletedPriceByDayBetween(string $clinicId, CarbonInterface $from, CarbonInterface $until, string $timezone, ?string $professionalId = null): array;

    public function countByStatusBetween(string $clinicId, CarbonInterface $from, CarbonInterface $until, ?string $professionalId = null): array;

    /**
     * @return array{count: int, amount: float}
     */
    public function countAndSumPriceWithStatusBetween(string $clinicId, AppointmentStatus $status, CarbonInterface $from, CarbonInterface $until): array;

    public function sumCompletedPriceByProcedureBetween(string $clinicId, CarbonInterface $from, CarbonInterface $until, ?string $professionalId = null): array;

    public function sumCompletedPriceByProfessionalBetween(string $clinicId, CarbonInterface $from, CarbonInterface $until): array;
}
