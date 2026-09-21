<?php

declare(strict_types=1);

namespace App\Repositories\Contracts;

use App\Models\Procedure;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Pagination\LengthAwarePaginator;

interface ProcedureRepositoryInterface extends HasUniqueNamePerClinic, ScopedByClinic
{
    public function list(string $clinicId, ?string $search = null, ?bool $active = null): LengthAwarePaginator;

    /**
     * @param  list<string>  $equipmentIds
     * @param  list<string>  $professionalIds
     */
    public function create(array $data, array $equipmentIds, array $professionalIds): Procedure;

    /**
     * @param  list<string>  $equipmentIds
     * @param  list<string>  $professionalIds
     */
    public function update(Procedure $procedure, array $data, array $equipmentIds, array $professionalIds): Procedure;

    public function deactivate(Procedure $procedure): Procedure;

    public function activate(Procedure $procedure): Procedure;

    public function delete(Procedure $procedure): void;

    /**
     * Busca um procedimento ativo da clínica, ou null se inexistente/inativo.
     */
    public function findActiveForClinic(string $clinicId, string $id): ?Procedure;

    /**
     * Procedimentos que o cliente pode agendar pelo portal: ativos e liberados
     * para agendamento online, ordenados por nome.
     *
     * @return Collection<int, Procedure>
     */
    public function bookableOnline(string $clinicId): Collection;

    /**
     * Profissionais ativos vinculados ao procedimento, ordenados por nome.
     *
     * @return Collection<int, User>
     */
    public function activeProfessionals(Procedure $procedure): Collection;

    /**
     * Indica se o profissional está ativo e habilitado a executar o
     * procedimento.
     */
    public function hasActiveProfessional(Procedure $procedure, string $professionalId): bool;

    /**
     * Desativados que ainda têm agendamento a partir do instante informado.
     *
     * @return Collection<int, Procedure>
     */
    public function inactiveWithUpcomingAppointments(string $clinicId, CarbonInterface $moment): Collection;
}
