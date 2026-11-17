<?php

declare(strict_types=1);

namespace App\Http\Requests\Clinical;

use Illuminate\Foundation\Http\FormRequest;

class StoreClinicalRecordRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'notes' => ['nullable', 'string', 'max:10000'],
            'skin_observations' => ['nullable', 'list', 'max:50'],
            'skin_observations.*' => ['filled', 'string', 'max:255'],
            'applied_products' => ['nullable', 'list', 'max:50'],
            'applied_products.*' => ['filled', 'string', 'max:255'],
        ];
    }

    public function bodyParameters(): array
    {
        return [
            'notes' => ['description' => 'Evolução clínica da sessão (texto livre). Opcional no rascunho; obrigatória para finalizar.', 'example' => 'Paciente evoluiu bem, sem intercorrências.'],
            'skin_observations' => ['description' => 'Checklist de observações de pele: lista de até 50 itens.', 'example' => ['hidratada', 'sem lesões']],
            'applied_products' => ['description' => 'Produtos aplicados na sessão: lista de até 50 itens.', 'example' => ['Ácido hialurônico', 'Vitamina C']],
        ];
    }
}
