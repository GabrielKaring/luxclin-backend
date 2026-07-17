<?php

declare(strict_types=1);

namespace App\Http\Requests\Privacy;

use App\Models\DataSubjectRequest;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreDataSubjectRequestRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'type' => ['required', Rule::in([DataSubjectRequest::TYPE_EXPORT, DataSubjectRequest::TYPE_DELETION])],
        ];
    }

    public function bodyParameters(): array
    {
        return [
            'type' => ['description' => 'Tipo de solicitação: export (portabilidade) ou deletion (exclusão).', 'example' => 'export'],
        ];
    }
}
