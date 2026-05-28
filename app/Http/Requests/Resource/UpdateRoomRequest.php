<?php

declare(strict_types=1);

namespace App\Http\Requests\Resource;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateRoomRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $clinicId = $this->user('api')?->clinic_id;
        $roomId = $this->route('room')?->id;

        return [
            'name' => [
                'required',
                'string',
                'max:255',
                Rule::unique('rooms', 'name')
                    ->ignore($roomId)
                    ->where('clinic_id', $clinicId)
                    ->whereNull('deleted_at'),
            ],
            'capacity' => ['required', 'integer', 'min:1'],
        ];
    }

    public function bodyParameters(): array
    {
        return [
            'name' => ['description' => 'Nome da sala (único por clínica).', 'example' => 'Sala 1'],
            'capacity' => ['description' => 'Capacidade máxima de pessoas na sala.', 'example' => 4],
        ];
    }
}
