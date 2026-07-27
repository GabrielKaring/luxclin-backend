<?php

declare(strict_types=1);

namespace App\Http\Requests\Clinical;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Str;

class CompareSessionsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * O banco guarda o uuid em minúsculas e o compara sem diferenciar caixa.
     * Normalizar antes de validar faz o `different` enxergar como iguais dois
     * envios do mesmo id em caixas distintas.
     */
    protected function prepareForValidation(): void
    {
        $this->merge(array_map(
            fn (mixed $id) => is_string($id) ? Str::lower($id) : $id,
            $this->only(['session_a', 'session_b']),
        ));
    }

    public function rules(): array
    {
        return [
            'session_a' => ['required', 'uuid'],
            'session_b' => ['required', 'uuid', 'different:session_a'],
        ];
    }

    public function queryParameters(): array
    {
        return [
            'session_a' => [
                'description' => 'Prontuário exibido do lado esquerdo da comparação.',
                'example' => '9b1f8c2e-4d3a-4c5b-8e7f-1a2b3c4d5e6f',
            ],
            'session_b' => [
                'description' => 'Prontuário exibido do lado direito da comparação.',
                'example' => '7c2e9d4f-5b6a-4d7c-9f8e-2b3c4d5e6f7a',
            ],
        ];
    }
}
