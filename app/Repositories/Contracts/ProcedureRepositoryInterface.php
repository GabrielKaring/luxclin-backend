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
    public function list(string $clinicId, int $perPage, ?string $search = null, ?bool $active = null): LengthAwarePaginator;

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

    public function findActiveForClinic(string $clinicId, string $id): ?Procedure;

    public function bookableOnline(string $clinicId): Collection;

    /**
     * @param  list<string>  $ids
     * @return Collection<int, Procedure>
     */
    public function findManyForClinic(string $clinicId, array $ids): Collection;

    /**
     * Profissionais ativos vinculados ao procedimento, ordenados por nome.
     *
     * @return Collection<int, User>
     */
    public function activeProfessionals(Procedure $procedure): Collection;

    /** Vínculo do profissional com o procedimento, ativo ou não: quem recusa o inativo é o serviço. */
    public function hasProfessional(Procedure $procedure, string $professionalId): bool;

    /**
     * Equipamentos que o procedimento exige, em ordem de id — a mesma ordem em que são travados.
     *
     * @return list<string>
     */
    public function equipmentIds(Procedure $procedure): array;

    /**
     * Desativados que ainda têm agendamento a partir do instante informado.
     *
     * @return Collection<int, Procedure>
     */
    public function inactiveWithUpcomingAppointments(string $clinicId, CarbonInterface $moment): Collection;
}
