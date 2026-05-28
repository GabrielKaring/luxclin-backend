<?php

declare(strict_types=1);

namespace App\Services\Resource;

use App\Models\Procedure;
use App\Models\User;
use App\Repositories\Contracts\ProcedureRepositoryInterface;
use Illuminate\Pagination\LengthAwarePaginator;

class ProcedureService
{
    public function __construct(
        private readonly ProcedureRepositoryInterface $procedures,
    ) {}

    public function list(User $admin, ?string $search = null, ?bool $active = null): LengthAwarePaginator
    {
        return $this->procedures->list($admin->clinic_id, $search, $active);
    }

    public function create(
        User $admin,
        string $name,
        int $durationMinutes,
        float $price,
        string $commissionType,
        float $commissionValue,
        ?string $description,
        bool $roomRequired,
        bool $availableOnline,
        array $equipmentIds,
    ): Procedure {
        return $this->procedures->create([
            'clinic_id' => $admin->clinic_id,
            'name' => $name,
            'duration_minutes' => $durationMinutes,
            'price' => $price,
            'commission_type' => $commissionType,
            'commission_value' => $commissionValue,
            'description' => $description,
            'room_required' => $roomRequired,
            'available_online' => $availableOnline,
        ], $equipmentIds);
    }

    public function update(
        Procedure $procedure,
        string $name,
        int $durationMinutes,
        float $price,
        string $commissionType,
        float $commissionValue,
        ?string $description,
        bool $roomRequired,
        bool $availableOnline,
        array $equipmentIds,
    ): Procedure {
        return $this->procedures->update($procedure, [
            'name' => $name,
            'duration_minutes' => $durationMinutes,
            'price' => $price,
            'commission_type' => $commissionType,
            'commission_value' => $commissionValue,
            'description' => $description,
            'room_required' => $roomRequired,
            'available_online' => $availableOnline,
        ], $equipmentIds);
    }

    public function deactivate(Procedure $procedure): Procedure
    {
        return $this->procedures->deactivate($procedure);
    }
}
