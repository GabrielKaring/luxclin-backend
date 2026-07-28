<?php

declare(strict_types=1);

namespace App\Repositories\Contracts;

use App\Models\Appointment;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

interface AppointmentRepositoryInterface
{
    /**
     * Indica se existe agendamento ativo que se sobrepõe ao intervalo para o
     * recurso informado (coluna professional_id, room_id ou equipment_id).
     *
     * @param  bool  $lock  aplica lock pessimista (FOR UPDATE) — RN05
     */
    public function hasOverlap(
        string $clinicId,
        string $column,
        string $resourceId,
        Carbon $startsAt,
        Carbon $endsAt,
        bool $lock = false,
        ?string $ignoreId = null,
    ): bool;

    public function create(array $data): Appointment;

    /**
     * Agendamentos que intersectam o intervalo, com relações carregadas para a
     * grade de agenda. Filtra por profissional quando informado.
     *
     * @return Collection<int, Appointment>
     */
    public function listForRange(string $clinicId, Carbon $from, Carbon $to, ?string $professionalId = null): Collection;

    public function findForClinic(string $clinicId, string $id): ?Appointment;

    /**
     * Agendamento do próprio cliente, garantindo ownership no portal.
     */
    public function findForClient(string $clientId, string $id): ?Appointment;

    /**
     * Histórico do cliente no portal, do mais recente para o mais antigo.
     *
     * @return LengthAwarePaginator<Appointment>
     */
    public function listForClient(string $clientId, int $perPage = 15): LengthAwarePaginator;

    /**
     * @param  array<string, mixed>  $data
     */
    public function update(Appointment $appointment, array $data): Appointment;

    /**
     * Agendamentos ativos (não cancelados/no_show) que intersectam o intervalo
     * do dia, usados para o cálculo de disponibilidade.
     *
     * @return Collection<int, Appointment>
     */
    public function activeBetween(string $clinicId, Carbon $from, Carbon $to): Collection;
}
