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
     * Indica se existe agendamento ativo que se sobrepõe ao intervalo para o
     * recurso informado (coluna professional_id, room_id ou equipment_id).
     *
     * @param  bool  $lock  aplica lock pessimista (FOR UPDATE) — RN05
     */
    public function hasOverlap(
        string $clinicId,
        string $column,
        string $resourceId,
        CarbonInterface $startsAt,
        CarbonInterface $endsAt,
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
    public function listForRange(string $clinicId, CarbonInterface $from, CarbonInterface $to, ?string $professionalId = null): Collection;

    public function findForClinic(string $clinicId, string $id): ?Appointment;

    /**
     * Agendamento do próprio cliente, garantindo ownership no portal.
     */
    public function findForClient(string $clientId, string $id): ?Appointment;

    /**
     * Histórico do cliente no portal. Sem recorte, do mais recente para o mais
     * antigo; `upcoming` inverte a ordem, porque o próximo é o que interessa.
     *
     * @return LengthAwarePaginator<Appointment>
     */
    public function listForClient(string $clientId, ClientAppointmentFilters $filters): LengthAwarePaginator;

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
    public function activeBetween(string $clinicId, CarbonInterface $from, CarbonInterface $to): Collection;

    /**
     * Agendamentos ainda em aberto que começam depois do instante informado —
     * os únicos que uma mudança na grade de funcionamento ainda alcança.
     *
     * O corte é pelo instante, não pelo dia: o que já começou hoje de manhã é
     * histórico mesmo que a data seja a de hoje.
     *
     * @return Collection<int, Appointment>
     */
    public function openStartingAfter(string $clinicId, CarbonInterface $moment): Collection;

    /**
     * Próximos agendamentos ainda em aberto de um profissional, do mais cedo ao
     * mais tarde, com cliente e procedimento já carregados.
     *
     * Aqui `$moment` é inclusivo, ao contrário do `openStartingAfter`: quem abre
     * o painel na hora exata do próprio atendimento precisa vê-lo na lista.
     *
     * @return Collection<int, Appointment>
     */
    public function upcomingOpenForProfessional(string $clinicId, string $professionalId, CarbonInterface $moment, int $limit): Collection;

    /** Soma os concluídos de `$from` (inclusivo) até `$until` (exclusivo), de um profissional ou da clínica toda. */
    public function sumCompletedPriceBetween(string $clinicId, CarbonInterface $from, CarbonInterface $until, ?string $professionalId = null): float;

    /**
     * Mesma janela, somada por dia, em ordem cronológica. Só volta dia com
     * atendimento concluído — completar o mês é de quem monta a série.
     *
     * @return array<string, float> Y-m-d no fuso da clínica => faturamento
     */
    public function sumCompletedPriceByDayBetween(string $clinicId, CarbonInterface $from, CarbonInterface $until, string $timezone, ?string $professionalId = null): array;

    /**
     * Quantidade de agendamentos por status na janela, agregada no banco, de um
     * profissional ou da clínica toda. Status sem ocorrência não aparece na chave.
     *
     * @return array<string, int>
     */
    public function countByStatusBetween(string $clinicId, CarbonInterface $from, CarbonInterface $until, ?string $professionalId = null): array;

    /**
     * Mesma janela, somada por procedimento e já ordenada pelo faturamento.
     *
     * @return list<array{procedure_id: string, name: string, is_deleted: bool, revenue: float, appointments_count: int}>
     */
    public function sumCompletedPriceByProcedureBetween(string $clinicId, CarbonInterface $from, CarbonInterface $until, ?string $professionalId = null): array;
}
