<?php

declare(strict_types=1);

namespace App\Http\Requests\Resource;

use App\Rules\ValidCommissionValue;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateProcedureRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $clinicId = $this->user('api')?->clinic_id;
        $procedureId = $this->route('procedure')?->id;

        return [
            'name' => [
                'required',
                'string',
                'max:255',
                Rule::unique('procedures', 'name')
                    ->ignore($procedureId)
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
            'equipment_ids.*' => [
                'uuid',
                Rule::exists('equipment', 'id')
                    ->where('clinic_id', $clinicId)
                    ->whereNull('deleted_at'),
            ],
        ];
    }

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
        ];
    }
}
