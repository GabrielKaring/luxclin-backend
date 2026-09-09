<?php

declare(strict_types=1);

namespace App\Http\Requests\Resource;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class IndexProcedureRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'search' => ['nullable', 'string', 'max:255'],
            'active' => ['nullable', Rule::in(['true', 'false', '1', '0'])],
        ];
    }

    /**
     * Sem exemplo fixo o Scribe sorteia um valor do `Rule::in` a cada geração,
     * e a spec versionada deixaria de sair igual em toda máquina.
     *
     * @return array<string, array<string, mixed>>
     */
    public function queryParameters(): array
    {
        return [
            'search' => [
                'description' => 'Busca por nome do procedimento.',
                'example' => 'Limpeza',
            ],
            'active' => [
                'description' => 'Filtra por ativo: true, false, 1 ou 0.',
                'example' => 'true',
            ],
        ];
    }

    /**
     * Normaliza o filtro `active` em booleano de três estados (true/false/null).
     */
    public function activeFilter(): ?bool
    {
        return match ($this->query('active')) {
            'true', '1' => true,
            'false', '0' => false,
            default => null,
        };
    }
}
