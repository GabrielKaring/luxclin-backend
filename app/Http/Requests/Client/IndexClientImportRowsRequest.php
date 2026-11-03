<?php

declare(strict_types=1);

namespace App\Http\Requests\Client;

use App\Enums\ClientImportRowStatus;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class IndexClientImportRowsRequest extends FormRequest
{
    private const DEFAULT_PER_PAGE = 50;

    private const MAX_PER_PAGE = 200;

    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'status' => ['nullable', Rule::enum(ClientImportRowStatus::class)],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:'.self::MAX_PER_PAGE],
        ];
    }

    public function messages(): array
    {
        return [
            'status.enum' => 'Situação inválida. Use valid, duplicated, rejected ou imported.',
        ];
    }

    public function perPage(): int
    {
        return (int) ($this->validated('per_page') ?? self::DEFAULT_PER_PAGE);
    }

    public function queryParameters(): array
    {
        return [
            'status' => ['description' => 'Filtra pela situação da linha: valid, duplicated, rejected ou imported.', 'example' => 'rejected'],
            'page' => ['description' => 'Página, a partir de 1.', 'example' => 1],
            'per_page' => ['description' => 'Linhas por página, de 1 a 200. Ausente, 50.', 'example' => 50],
        ];
    }
}
