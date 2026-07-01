<?php

declare(strict_types=1);

namespace App\Http\Requests\Clinical;

use Illuminate\Foundation\Http\FormRequest;

class StoreAddendumRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'notes' => ['required', 'string', 'max:10000'],
        ];
    }

    public function bodyParameters(): array
    {
        return [
            'notes' => ['description' => 'Texto do adendo ao prontuário finalizado.', 'example' => 'Complemento: paciente relatou leve vermelhidão após 24h.'],
        ];
    }
}
