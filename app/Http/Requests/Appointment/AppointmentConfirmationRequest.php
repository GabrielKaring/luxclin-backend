<?php

declare(strict_types=1);

namespace App\Http\Requests\Appointment;

use Illuminate\Foundation\Http\FormRequest;

abstract class AppointmentConfirmationRequest extends FormRequest
{
    protected const TOKEN_DOC = [
        'token' => [
            'description' => 'Token do link de confirmação enviado no lembrete por e-mail.',
            'example' => 'Hn3kQ8vZ...',
        ],
    ];

    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, list<string>>
     */
    public function rules(): array
    {
        return [
            'token' => ['required', 'string', 'max:128'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'token.required' => 'O link de confirmação é obrigatório.',
            'token.string' => 'O link de confirmação é inválido.',
            'token.max' => 'O link de confirmação é inválido.',
        ];
    }

    /**
     * A consulta lê o token da query e a confirmação, do corpo.
     *
     * @return array<string, mixed>
     */
    public function validationData(): array
    {
        return $this->isMethod('GET') ? $this->query() : $this->getInputSource()->all();
    }
}
