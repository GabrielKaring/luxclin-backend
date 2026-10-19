<?php

declare(strict_types=1);

namespace App\DTOs\Resource;

use App\Enums\CommissionType;
use App\Enums\ProcedureCategory;
use Illuminate\Foundation\Http\FormRequest;

readonly class ProcedureData
{
    /**
     * @param  list<string>  $equipmentIds
     * @param  list<string>  $professionalIds
     */
    public function __construct(
        public string $name,
        public int $durationMinutes,
        public float $price,
        public CommissionType $commissionType,
        public float $commissionValue,
        public ?string $description,
        public bool $roomRequired,
        public bool $availableOnline,
        public ?int $minAge,
        public ?int $maxAge,
        public array $equipmentIds,
        public array $professionalIds,
        public ?ProcedureCategory $category = null,
    ) {}

    public static function fromRequest(FormRequest $request): self
    {
        return new self(
            name: $request->input('name'),
            durationMinutes: (int) $request->input('duration_minutes'),
            price: (float) $request->input('price'),
            commissionType: CommissionType::from($request->input('commission_type')),
            commissionValue: (float) $request->input('commission_value'),
            description: $request->input('description'),
            roomRequired: (bool) $request->input('room_required', false),
            availableOnline: (bool) $request->input('available_online', false),
            minAge: $request->filled('min_age') ? (int) $request->input('min_age') : null,
            maxAge: $request->filled('max_age') ? (int) $request->input('max_age') : null,
            equipmentIds: $request->input('equipment_ids') ?? [],
            professionalIds: $request->input('professional_ids') ?? [],
            category: $request->filled('category') ? ProcedureCategory::from($request->input('category')) : null,
        );
    }

    /**
     * Atributos persistíveis do procedimento (sem os vínculos de equipamentos
     * e profissionais).
     *
     * @return array<string, mixed>
     */
    public function toAttributes(): array
    {
        return [
            'name' => $this->name,
            'duration_minutes' => $this->durationMinutes,
            'price' => $this->price,
            'commission_type' => $this->commissionType,
            'commission_value' => $this->commissionValue,
            'description' => $this->description,
            'category' => $this->category,
            'room_required' => $this->roomRequired,
            'available_online' => $this->availableOnline,
            'min_age' => $this->minAge,
            'max_age' => $this->maxAge,
        ];
    }
}
