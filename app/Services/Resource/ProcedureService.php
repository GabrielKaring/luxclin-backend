<?php

declare(strict_types=1);

namespace App\Services\Resource;

use App\DTOs\Resource\ProcedureData;
use App\Models\Procedure;
use App\Models\User;
use App\Repositories\Contracts\ProcedureRepositoryInterface;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;

class ProcedureService
{
    public function __construct(
        private readonly ProcedureRepositoryInterface $procedures,
    ) {}

    public function list(User $admin, int $perPage, ?string $search = null, ?bool $active = null): LengthAwarePaginator
    {
        return $this->procedures->list($admin->clinic_id, $perPage, $search, $active);
    }

    /**
     * @return Collection<int, Procedure>
     */
    public function listBookableOnline(User $client): Collection
    {
        return $this->procedures->bookableOnline($client->clinic_id);
    }

    public function create(User $admin, ProcedureData $data): Procedure
    {
        return DB::transaction(fn (): Procedure => $this->procedures->create(
            ['clinic_id' => $admin->clinic_id] + $data->toAttributes(),
            $data->equipmentIds,
            $data->professionalIds,
        ));
    }

    public function update(Procedure $procedure, ProcedureData $data): Procedure
    {
        return DB::transaction(fn (): Procedure => $this->procedures->update(
            $procedure,
            $data->toAttributes(),
            $data->equipmentIds,
            $data->professionalIds,
        ));
    }

    public function deactivate(Procedure $procedure): Procedure
    {
        return $this->procedures->deactivate($procedure);
    }

    public function activate(Procedure $procedure): Procedure
    {
        return $this->procedures->activate($procedure);
    }

    public function delete(Procedure $procedure): void
    {
        $this->procedures->delete($procedure);
    }
}
