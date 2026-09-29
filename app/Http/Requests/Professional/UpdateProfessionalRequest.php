<?php

declare(strict_types=1);

namespace App\Http\Requests\Professional;

use App\Http\Requests\Professional\Concerns\InteractsWithProfessionalRules;
use Illuminate\Foundation\Http\FormRequest;

class UpdateProfessionalRequest extends FormRequest
{
    use InteractsWithProfessionalRules;

    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return $this->professionalRules();
    }

    public function messages(): array
    {
        return $this->professionalMessages();
    }

    public function bodyParameters(): array
    {
        return $this->professionalBodyParameters();
    }
}
