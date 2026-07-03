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
