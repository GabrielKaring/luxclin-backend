<?php

declare(strict_types=1);

namespace App\Http\Requests\Resource\Concerns;

use App\Enums\CommissionType;
use App\Enums\ProcedureCategory;
use App\Repositories\Contracts\EquipmentRepositoryInterface;
use App\Repositories\Contracts\ProcedureRepositoryInterface;
use App\Repositories\Contracts\UserRepositoryInterface;
use App\Rules\BelongsToClinic;
use App\Rules\HasRoleInClinic;
use App\Rules\UniqueNameInClinic;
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
        return [
            'name' => [
                'required',
                'string',
                'max:255',
                new UniqueNameInClinic(ProcedureRepositoryInterface::class, $ignoreId),
            ],
            'description' => ['nullable', 'string', 'max:1000'],
            'category' => ['nullable', Rule::enum(ProcedureCategory::class)],
            'duration_minutes' => ['required', 'integer', 'min:15', 'max:480'],
            'price' => ['required', 'numeric', 'gt:0'],
            'commission_type' => ['required', Rule::enum(CommissionType::class)],
            'commission_value' => ['required', 'numeric', 'min:0', new ValidCommissionValue],
            'room_required' => ['boolean'],
            'available_online' => ['boolean'],
            'min_age' => ['nullable', 'integer', 'min:0', 'max:120', 'required_with:max_age'],
            'max_age' => ['nullable', 'integer', 'min:0', 'max:120', Rule::when($this->filled('min_age'), ['gte:min_age'])],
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
            'category' => ['description' => 'Categoria do procedimento: facial, body, technology, injectable, evaluation ou other. Nulo ou omitido deixa o procedimento sem categoria.', 'example' => 'facial'],
            'duration_minutes' => ['description' => 'Duração em minutos (mín 15, máx 480).', 'example' => 60],
            'price' => ['description' => 'Preço do procedimento em reais.', 'example' => 150.00],
            'commission_type' => ['description' => 'Tipo de comissão: percentage ou fixed.', 'example' => 'percentage'],
            'commission_value' => ['description' => 'Valor da comissão (% ou fixo em reais).', 'example' => 20],
            'room_required' => ['description' => 'Indica se o procedimento requer sala dedicada.', 'example' => false],
            'available_online' => ['description' => 'Indica se o procedimento é exibido no portal do cliente.', 'example' => true],
            'min_age' => ['description' => 'Idade mínima recomendada para o procedimento. Nulo significa restrição não declarada.', 'example' => 18],
            'max_age' => ['description' => 'Idade máxima recomendada. Nulo com min_age preenchido significa mínima sem teto.', 'example' => null],
            'equipment_ids' => ['description' => 'Lista de IDs de equipamentos necessários.', 'example' => []],
            'professional_ids' => ['description' => 'Lista de IDs dos profissionais habilitados a executar o procedimento.', 'example' => []],
        ];
    }
}
