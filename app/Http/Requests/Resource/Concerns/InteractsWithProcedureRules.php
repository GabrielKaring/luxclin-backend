<?php

declare(strict_types=1);

namespace App\Http\Requests\Resource\Concerns;

use App\Repositories\Contracts\EquipmentRepositoryInterface;
use App\Repositories\Contracts\UserRepositoryInterface;
use App\Rules\BelongsToClinic;
use App\Rules\HasRoleInClinic;
use App\Rules\ValidCommissionValue;
use Illuminate\Validation\Rule;

trait InteractsWithProcedureRules
{
    /**
     * Regras de validação compartilhadas entre criação e atualização de procedimentos.
     *
     * @return array<string, mixed>
     */
    protected function procedureRules(?string $ignoreId = null): array
    {
        $clinicId = $this->user('api')?->clinic_id;

        return [
            'name' => [
                'required',
                'string',
                'max:255',
                Rule::unique('procedures', 'name')
                    ->ignore($ignoreId)
                    ->where('clinic_id', $clinicId)
                    ->whereNull('deleted_at'),
            ],
            'description' => ['nullable', 'string', 'max:1000'],
            'duration_minutes' => ['required', 'integer', 'min:15', 'max:480'],
            'price' => ['required', 'numeric', 'gt:0'],
            'commission_type' => ['required', Rule::in(['percentage', 'fixed'])],
            'commission_value' => ['required', 'numeric', 'min:0', new ValidCommissionValue],
            'room_required' => ['boolean'],
            'available_online' => ['boolean'],
            'equipment_ids' => ['nullable', 'array'],
            'equipment_ids.*' => ['uuid', new BelongsToClinic(EquipmentRepositoryInterface::class)],
            'professional_ids' => ['nullable', 'array'],
            'professional_ids.*' => [
                'uuid',
                new BelongsToClinic(UserRepositoryInterface::class),
                new HasRoleInClinic('professional', 'owner'),
            ],
        ];
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public function bodyParameters(): array
    {
        return [
            'name' => ['description' => 'Nome do procedimento (único por clínica).', 'example' => 'Limpeza de Pele'],
            'description' => ['description' => 'Descrição opcional do procedimento.', 'example' => 'Limpeza profunda com extração.'],
            'duration_minutes' => ['description' => 'Duração em minutos (mín 15, máx 480).', 'example' => 60],
            'price' => ['description' => 'Preço do procedimento em reais.', 'example' => 150.00],
            'commission_type' => ['description' => 'Tipo de comissão: percentage ou fixed.', 'example' => 'percentage'],
            'commission_value' => ['description' => 'Valor da comissão (% ou fixo em reais).', 'example' => 20],
            'room_required' => ['description' => 'Indica se o procedimento requer sala dedicada.', 'example' => false],
            'available_online' => ['description' => 'Indica se o procedimento é exibido no portal do cliente.', 'example' => true],
            'equipment_ids' => ['description' => 'Lista de IDs de equipamentos necessários.', 'example' => []],
            'professional_ids' => ['description' => 'Lista de IDs dos profissionais habilitados a executar o procedimento.', 'example' => []],
        ];
    }
}
