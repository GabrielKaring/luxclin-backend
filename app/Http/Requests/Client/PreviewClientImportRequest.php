<?php

declare(strict_types=1);

namespace App\Http\Requests\Client;

use App\Http\Requests\Client\Concerns\InteractsWithClientImportOptions;
use App\Rules\ValidClientImportMapping;
use Illuminate\Foundation\Http\FormRequest;

class PreviewClientImportRequest extends FormRequest
{
    use InteractsWithClientImportOptions;

    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'mapping' => ['nullable', 'array'],
            ...$this->defaultGenderRules(),
        ];
    }

    public function messages(): array
    {
        return [
            'mapping.array' => ValidClientImportMapping::NOT_AN_OBJECT,
            ...$this->defaultGenderMessages(),
        ];
    }

    public function bodyParameters(): array
    {
        return $this->importOptionsBodyParameters(', sobre o cabeçalho do arquivo já enviado');
    }
}
