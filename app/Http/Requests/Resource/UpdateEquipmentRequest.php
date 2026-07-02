<?php

declare(strict_types=1);

namespace App\Http\Requests\Resource;

use App\Http\Requests\Resource\Concerns\InteractsWithEquipmentRules;
use Illuminate\Foundation\Http\FormRequest;

class UpdateEquipmentRequest extends FormRequest
{
    use InteractsWithEquipmentRules;

    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return $this->equipmentRules($this->route('equipment')?->id);
    }
}
