<?php

declare(strict_types=1);

namespace App\Repositories\Contracts;

use App\Models\Procedure;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Pagination\LengthAwarePaginator;

interface ProcedureRepositoryInterface
{
    public function list(string $clinicId, ?string $search = null, ?bool $active = null): LengthAwarePaginator;

    public function create(array $data, array $equipmentIds): Procedure;

    public function update(Procedure $procedure, array $data, array $equipmentIds): Procedure;

    public function deactivate(Procedure $procedure): Procedure;

    /**
     * Busca um procedimento ativo da clínica, ou null se inexistente/inativo.
     */
    public function findActiveForClinic(string $clinicId, string $id): ?Procedure;

    /**
     * Profissionais ativos vinculados ao procedimento, ordenados por nome.
     *
     * @return Collection<int, User>
     */
    public function activeProfessionals(Procedure $procedure): Collection;
}
