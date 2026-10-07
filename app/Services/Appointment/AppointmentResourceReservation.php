<?php

declare(strict_types=1);

namespace App\Services\Appointment;

use App\Enums\ResourceConflictKind;
use App\Exceptions\ResourceConflictException;
use App\Models\Appointment;
use App\Models\Equipment;
use App\Models\Room;
use App\Repositories\Contracts\AppointmentRepositoryInterface;
use App\Repositories\Contracts\EquipmentRepositoryInterface;
use App\Repositories\Contracts\MaintenanceWindowRepositoryInterface;
use App\Repositories\Contracts\RoomRepositoryInterface;
use App\Repositories\Contracts\UserRepositoryInterface;
use Illuminate\Database\QueryException;
use Illuminate\Validation\ValidationException;

class AppointmentResourceReservation
{
    public function __construct(
        private readonly AppointmentRepositoryInterface $appointments,
        private readonly UserRepositoryInterface $users,
        private readonly RoomRepositoryInterface $rooms,
        private readonly EquipmentRepositoryInterface $equipment,
        private readonly MaintenanceWindowRepositoryInterface $maintenance,
    ) {}

    /**
     * @param  list<string>  $roomIds
     */
    public function lockProfessionalAndRooms(string $professionalId, array $roomIds): void
    {
        $this->users->lockForUpdate($professionalId);

        if ($roomIds !== []) {
            $this->rooms->lockForUpdate($roomIds);
        }
    }

    /**
     * @param  list<string>  $equipmentIds
     */
    public function lockEquipment(array $equipmentIds): void
    {
        if ($equipmentIds !== []) {
            $this->equipment->lockForUpdate($equipmentIds);
        }
    }

    /**
     * @param  list<string>  $equipmentIds
     */
    public function inactiveEquipment(string $clinicId, array $equipmentIds): ?Equipment
    {
        if ($equipmentIds === []) {
            return null;
        }

        return $this->equipment->findManyForClinic($clinicId, $equipmentIds)
            ->first(fn (Equipment $equipment): bool => ! $equipment->is_active);
    }

    /**
     * @param  list<string>  $roomIds  candidatas, em ordem de preferência
     * @param  string|null  $ignoreId  agendamento editado, que não conflita consigo mesmo
     * @param  callable(string): Appointment  $persist  recebe a sala escolhida
     *
     * @throws ValidationException
     * @throws ResourceConflictException
     */
    public function reserve(
        string $professionalId,
        array $roomIds,
        AppointmentPlan $plan,
        ?string $ignoreId,
        callable $persist,
    ): Appointment {
        $clinicId = $plan->clinic->id;

        $this->assertEquipmentActive($clinicId, $plan);

        $roomIds = $this->roomsOutOfMaintenance($clinicId, $roomIds, $plan);

        $this->assertEquipmentOutOfMaintenance($clinicId, $plan);

        if ($this->appointments->hasOverlap($clinicId, 'professional_id', $professionalId, $plan->startsAt, $plan->endsAt, lock: true, ignoreId: $ignoreId)) {
            throw new ResourceConflictException('O profissional já possui um agendamento nesse horário.', ResourceConflictKind::Professional);
        }

        $roomId = $this->firstFreeRoom($clinicId, $roomIds, $plan, $ignoreId)
            ?? throw new ResourceConflictException('A sala já está ocupada nesse horário.', ResourceConflictKind::Room);

        if ($this->appointments->hasEquipmentOverlap($clinicId, $plan->equipmentIds, $plan->startsAt, $plan->endsAt, lock: true, ignoreId: $ignoreId)) {
            throw new ResourceConflictException('O equipamento necessário está em uso nesse horário.', ResourceConflictKind::Equipment);
        }

        try {
            return $persist($roomId);
        } catch (QueryException $e) {
            throw ResourceConflictException::fromOverlapViolation($e) ?? $e;
        }
    }

    /**
     * @param  list<string>  $roomIds
     * @return list<string>
     *
     * @throws ValidationException
     */
    private function roomsOutOfMaintenance(string $clinicId, array $roomIds, AppointmentPlan $plan): array
    {
        $available = array_values(array_filter(
            $roomIds,
            fn (string $roomId): bool => ! $this->maintenance->overlaps($clinicId, Room::class, $roomId, $plan->startsAt, $plan->endsAt),
        ));

        if ($available === []) {
            throw ValidationException::withMessages([
                'room_id' => ['Sala em manutenção no período escolhido.'],
            ]);
        }

        return $available;
    }

    /**
     * @throws ValidationException
     */
    private function assertEquipmentActive(string $clinicId, AppointmentPlan $plan): void
    {
        $inactive = $this->inactiveEquipment($clinicId, $plan->equipmentIds);

        if ($inactive !== null) {
            throw ValidationException::withMessages([
                'procedure_id' => ["O equipamento {$inactive->name} está inativo."],
            ]);
        }
    }

    /**
     * @throws ValidationException
     */
    private function assertEquipmentOutOfMaintenance(string $clinicId, AppointmentPlan $plan): void
    {
        foreach ($plan->equipmentIds as $equipmentId) {
            if ($this->maintenance->overlaps($clinicId, Equipment::class, $equipmentId, $plan->startsAt, $plan->endsAt)) {
                throw ValidationException::withMessages([
                    'procedure_id' => ['O equipamento deste procedimento está em manutenção no período escolhido.'],
                ]);
            }
        }
    }

    /**
     * @param  list<string>  $roomIds
     */
    private function firstFreeRoom(string $clinicId, array $roomIds, AppointmentPlan $plan, ?string $ignoreId): ?string
    {
        foreach ($roomIds as $roomId) {
            if (! $this->appointments->hasOverlap($clinicId, 'room_id', $roomId, $plan->startsAt, $plan->endsAt, lock: true, ignoreId: $ignoreId)) {
                return $roomId;
            }
        }

        return null;
    }
}
