<?php

declare(strict_types=1);

namespace App\Services\Appointment;

use App\DTOs\Appointment\ConflictingReservation;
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

        $busyProfessional = $this->professionalConflict($clinicId, $professionalId, $plan, $ignoreId, lock: true);

        if ($busyProfessional !== null) {
            throw new ResourceConflictException('O profissional já possui um agendamento nesse horário.', ResourceConflictKind::Professional, resource: $busyProfessional);
        }

        $roomId = $this->firstFreeRoom($clinicId, $roomIds, $plan, $ignoreId);

        $busyEquipment = $this->equipmentConflict($clinicId, $plan, $ignoreId, lock: true);

        if ($busyEquipment !== null) {
            throw new ResourceConflictException('O equipamento necessário está em uso nesse horário.', ResourceConflictKind::Equipment, resource: $busyEquipment);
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
     * O agendamento que ocupa o recurso do conflito, lido sem trava — é o que
     * se consegue apontar depois que a transação perdeu a corrida para a
     * constraint do banco.
     */
    public function conflictOf(
        ResourceConflictKind $kind,
        string $professionalId,
        string $roomId,
        AppointmentPlan $plan,
        ?string $ignoreId,
    ): ?ConflictingReservation {
        $clinicId = $plan->clinic->id;

        return match ($kind) {
            ResourceConflictKind::Professional => $this->professionalConflict($clinicId, $professionalId, $plan, $ignoreId, lock: false),
            ResourceConflictKind::Room => $this->roomConflict($clinicId, $roomId, $plan, $ignoreId, lock: false),
            ResourceConflictKind::Equipment => $this->equipmentConflict($clinicId, $plan, $ignoreId, lock: false),
            ResourceConflictKind::Appointments, ResourceConflictKind::OnboardingStep => null,
        };
    }

    /**
     * A primeira sala livre entre as candidatas; com todas ocupadas, o
     * conflito aponta a da primeira candidata.
     *
     * @param  list<string>  $roomIds
     *
     * @throws ResourceConflictException
     */
    private function firstFreeRoom(string $clinicId, array $roomIds, AppointmentPlan $plan, ?string $ignoreId): string
    {
        $busyRoom = null;

        foreach ($roomIds as $roomId) {
            $conflict = $this->roomConflict($clinicId, $roomId, $plan, $ignoreId, lock: true);

            if ($conflict === null) {
                return $roomId;
            }

            $busyRoom ??= $conflict;
        }

        throw new ResourceConflictException('A sala já está ocupada nesse horário.', ResourceConflictKind::Room, resource: $busyRoom);
    }

    private function professionalConflict(string $clinicId, string $professionalId, AppointmentPlan $plan, ?string $ignoreId, bool $lock): ?ConflictingReservation
    {
        $blocking = $this->appointments->firstOverlap($clinicId, 'professional_id', $professionalId, $plan->startsAt, $plan->endsAt, $lock, $ignoreId);

        return $blocking === null ? null : new ConflictingReservation(
            $blocking->professional->id,
            $blocking->professional->name,
            $blocking->starts_at,
            $blocking->ends_at,
        );
    }

    private function roomConflict(string $clinicId, string $roomId, AppointmentPlan $plan, ?string $ignoreId, bool $lock): ?ConflictingReservation
    {
        $blocking = $this->appointments->firstOverlap($clinicId, 'room_id', $roomId, $plan->startsAt, $plan->endsAt, $lock, $ignoreId);

        return $blocking === null ? null : new ConflictingReservation(
            $blocking->room->id,
            $blocking->room->name,
            $blocking->starts_at,
            $blocking->ends_at,
        );
    }

    private function equipmentConflict(string $clinicId, AppointmentPlan $plan, ?string $ignoreId, bool $lock): ?ConflictingReservation
    {
        $blocking = $this->appointments->firstEquipmentOverlap($clinicId, $plan->equipmentIds, $plan->startsAt, $plan->endsAt, $lock, $ignoreId);

        $equipment = $blocking?->equipment->first();

        return $equipment === null ? null : new ConflictingReservation($equipment->id, $equipment->name, $blocking->starts_at, $blocking->ends_at);
    }
}
