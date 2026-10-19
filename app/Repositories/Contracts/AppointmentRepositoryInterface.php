<?php

declare(strict_types=1);

namespace App\Repositories\Contracts;

use App\DTOs\Portal\ClientAppointmentFilters;
use App\Models\Appointment;
use Carbon\CarbonInterface;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;

interface AppointmentRepositoryInterface
{
    /**
     * O agendamento de início mais cedo que ocupa o recurso no intervalo, com
     * profissional e sala carregados.
     *
     * @param  bool  $lock  aplica lock pessimista (FOR UPDATE)
     */
    public function firstOverlap(
        string $clinicId,
        string $column,
        string $resourceId,
        CarbonInterface $startsAt,
        CarbonInterface $endsAt,
        bool $lock = false,
        ?string $ignoreId = null,
    ): ?Appointment;

    /**
     * O agendamento de início mais cedo que reserva algum dos equipamentos no
     * intervalo; no empate, o do equipamento de menor nome. Carrega só os
     * equipamentos pedidos que ele reserva, por nome.
     *
     * @param  list<string>  $equipmentIds
     * @param  bool  $lock  aplica lock pessimista (FOR UPDATE)
     */
    public function firstEquipmentOverlap(
        string $clinicId,
        array $equipmentIds,
        CarbonInterface $startsAt,
        CarbonInterface $endsAt,
        bool $lock = false,
        ?string $ignoreId = null,
    ): ?Appointment;

    /**
     * @param  array<string, mixed>  $data
     * @param  list<string>  $equipmentIds  equipamentos que o agendamento reserva
     */
    public function create(array $data, array $equipmentIds = []): Appointment;

    /**
     * @return Collection<int, Appointment>
     */
    public function listForRange(string $clinicId, CarbonInterface $from, CarbonInterface $to, ?string $professionalId = null): Collection;

    /**
     * @param  bool  $lock  trava a linha do agendamento (FOR UPDATE)
     */
    public function findForClinic(string $clinicId, string $id, bool $lock = false): ?Appointment;

    /**
     * Trava a linha do agendamento (FOR UPDATE).
     */
    public function findForClientForUpdate(string $clientId, string $id): ?Appointment;

    /**
     * @return LengthAwarePaginator<Appointment>
     */
    public function listForClient(string $clientId, ClientAppointmentFilters $filters): LengthAwarePaginator;

    /**
     * Toda gravação leva o período e a ocupação do agendamento para os
     * equipamentos que ele reserva.
     *
     * @param  array<string, mixed>  $data
     * @param  list<string>|null  $equipmentIds  substitui os equipamentos reservados; null mantém os atuais
     */
    public function update(Appointment $appointment, array $data, ?array $equipmentIds = null): Appointment;

    /**
     * Regrava período e ocupação dos equipamentos reservados a partir do estado
     * atual do agendamento — removido não ocupa, seja qual for o status.
     */
    public function refreshEquipmentReservation(Appointment $appointment): void;

    /**
     * Com os equipamentos reservados carregados.
     *
     * @return Collection<int, Appointment>
     */
    public function activeBetween(string $clinicId, CarbonInterface $from, CarbonInterface $to): Collection;

    /**
     * @return Collection<int, Appointment>
     */
    public function openStartingAfter(string $clinicId, CarbonInterface $moment): Collection;

    /**
     * Trava as linhas (FOR UPDATE), em ordem de id.
     *
     * @param  list<string>  $ids
     * @return Collection<int, Appointment> os que continuam em aberto depois da trava
     */
    public function lockStillOpen(string $clinicId, array $ids): Collection;

    /**
     * Trava as linhas (FOR UPDATE), em ordem de id.
     *
     * @return Collection<int, Appointment>
     */
    public function openInRoomOverlapping(string $clinicId, string $roomId, CarbonInterface $from, CarbonInterface $to, CarbonInterface $moment): Collection;

    /**
     * @return Collection<int, Appointment>
     */
    public function upcomingOpenForProfessional(string $clinicId, string $professionalId, CarbonInterface $moment, int $limit): Collection;

    /**
     * Trava as linhas (FOR UPDATE), em ordem de id.
     *
     * @return Collection<int, Appointment>
     */
    public function openForProfessionalStartingAfter(string $clinicId, string $professionalId, CarbonInterface $moment): Collection;

    public function countOpenForProfessionalOverlapping(string $clinicId, string $professionalId, CarbonInterface $from, CarbonInterface $to): int;

    /** Soma os concluídos de `$from` (inclusivo) até `$until` (exclusivo), de um profissional ou da clínica toda. */
    public function sumCompletedPriceBetween(string $clinicId, CarbonInterface $from, CarbonInterface $until, ?string $professionalId = null): float;

    /**
     * Os concluídos que o sumCompletedPriceBetween soma, um a um, incluindo procedimento excluído e profissional desligado.
     *
     * @return Collection<int, Appointment>
     */
    public function completedBetween(string $clinicId, CarbonInterface $from, CarbonInterface $until, ?string $professionalId = null): Collection;

    /**
     * @return array<string, float> Y-m-d no fuso da clínica => faturamento
     */
    public function sumCompletedPriceByDayBetween(string $clinicId, CarbonInterface $from, CarbonInterface $until, string $timezone, ?string $professionalId = null): array;

    /**
     * @return array<string, int>
     */
    public function countByStatusBetween(string $clinicId, CarbonInterface $from, CarbonInterface $until, ?string $professionalId = null): array;

    /**
     * @return list<array{procedure_id: string, name: string, category: string|null, is_deleted: bool, revenue: float, appointments_count: int}>
     */
    public function sumCompletedPriceByProcedureBetween(string $clinicId, CarbonInterface $from, CarbonInterface $until, ?string $professionalId = null): array;

    /**
     * @return list<array{professional_id: string, name: string, is_deleted: bool, sessions: int, gross_revenue: float}>
     */
    public function sumCompletedPriceByProfessionalBetween(string $clinicId, CarbonInterface $from, CarbonInterface $until): array;
}
