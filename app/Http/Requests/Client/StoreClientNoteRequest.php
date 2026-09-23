<?php

declare(strict_types=1);

namespace App\Http\Requests\Client;

use Illuminate\Foundation\Http\FormRequest;

class StoreClientNoteRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'content' => ['required', 'string', 'max:5000'],
        ];
    }

    public function messages(): array
    {
        return [
            'content.required' => 'Escreva a anotação.',
            'content.max' => 'A anotação pode ter no máximo 5000 caracteres.',
        ];
    }

    public function bodyParameters(): array
    {
        return [
            'content' => ['description' => 'Texto livre da anotação clínica.', 'example' => 'Paciente relatou melhora da sensibilidade após a segunda sessão.'],
        ];
    }
}
