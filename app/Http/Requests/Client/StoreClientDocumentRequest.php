<?php

declare(strict_types=1);

namespace App\Http\Requests\Client;

use App\Enums\ClientDocumentCategory;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreClientDocumentRequest extends FormRequest
{
    private const MAX_SIZE_KB = 10240;

    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'file' => ['required', 'file', 'mimetypes:application/pdf,image/jpeg,image/png', 'max:'.self::MAX_SIZE_KB],
            'category' => ['required', 'string', Rule::in(ClientDocumentCategory::values())],
            'name' => ['nullable', 'string', 'max:255'],
        ];
    }

    public function messages(): array
    {
        return [
            'file.required' => 'Anexe o arquivo do documento.',
            'file.mimetypes' => 'Envie um PDF, JPEG ou PNG.',
            'file.max' => 'O arquivo pode ter no máximo 10 MB.',
            'category.in' => 'Categoria inválida. Use consent, exam, prescription ou other.',
        ];
    }

    public function bodyParameters(): array
    {
        return [
            'file' => ['description' => 'PDF, JPEG ou PNG de até 10 MB.'],
            'category' => ['description' => 'consent, exam, prescription ou other.', 'example' => 'consent'],
            'name' => ['description' => 'Nome exibido na ficha. Sem ele, vale o nome original do arquivo.', 'example' => 'Termo de consentimento assinado'],
        ];
    }
}
