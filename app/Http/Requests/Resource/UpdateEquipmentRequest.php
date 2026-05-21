<?php

declare(strict_types=1);

namespace App\Http\Requests\Resource;

use Illuminate\Foundation\Http\FormRequest;

class UpdateEquipmentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $clinicId = $this->user('api')?->clinic_id;
        $equipmentId = $this->route('equipment')?->id;

        $nameRules = ['required', 'string', 'max:255'];

        if ($clinicId) {
            $nameRules[] = "unique:equipment,name,{$equipmentId},id,clinic_id,{$clinicId},deleted_at,NULL";
        }

        return [
            'name' => $nameRules,
            'model' => ['nullable', 'string', 'max:255'],
            'serial_number' => ['nullable', 'string', 'max:255'],
            'room_id' => ['nullable', 'uuid', "exists:rooms,id,clinic_id,{$clinicId},deleted_at,NULL"],
        ];
    }
}
