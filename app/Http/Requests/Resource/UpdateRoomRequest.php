<?php

declare(strict_types=1);

namespace App\Http\Requests\Resource;

use Illuminate\Foundation\Http\FormRequest;

class UpdateRoomRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $clinicId = $this->user()->clinic_id;
        $roomId = $this->route('room')?->id;

        return [
            'name' => ['required', 'string', 'max:255', "unique:rooms,name,{$roomId},id,clinic_id,{$clinicId},deleted_at,NULL"],
            'capacity' => ['required', 'integer', 'min:1'],
        ];
    }
}
