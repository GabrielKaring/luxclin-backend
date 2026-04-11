<?php

declare(strict_types=1);

namespace App\Http\Requests\Auth;

use Illuminate\Foundation\Http\FormRequest;

class RefreshRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'refresh_token' => ['required', 'string'],
        ];
    }

    public function bodyParameters(): array
    {
        return [
            'refresh_token' => [
                'description' => 'Refresh token retornado no login ou no último refresh.',
                'example'     => 'def50200abc...',
            ],
        ];
    }

    public function messages(): array
    {
        return [
            'refresh_token.required' => 'O refresh token é obrigatório.',
        ];
    }
}
