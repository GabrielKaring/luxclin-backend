<?php

declare(strict_types=1);

namespace App\Http\Requests\Clinical;

use Illuminate\Foundation\Http\FormRequest;

class TimelineRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'appointment_id' => ['nullable', 'uuid'],
        ];
    }

    public function queryParameters(): array
    {
        return [
            'appointment_id' => [
                'description' => 'Restringe a linha do tempo ao prontuário deste atendimento.',
                'example' => '9b1f8c2e-4d3a-4c5b-8e7f-1a2b3c4d5e6f',
            ],
        ];
    }
}
