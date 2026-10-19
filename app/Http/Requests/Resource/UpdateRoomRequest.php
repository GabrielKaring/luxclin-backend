<?php

declare(strict_types=1);

namespace App\Http\Requests\Resource;

use App\Http\Requests\Resource\Concerns\InteractsWithRoomRules;
use Illuminate\Foundation\Http\FormRequest;

class UpdateRoomRequest extends FormRequest
{
    use InteractsWithRoomRules;

    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return $this->roomRules($this->route('room')?->id);
    }
}
