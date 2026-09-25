<?php

declare(strict_types=1);

namespace App\Http\Requests\Dashboard;

use Illuminate\Foundation\Http\FormRequest;

class DashboardActivityRequest extends FormRequest
{
    private const DEFAULT_LIMIT = 10;

    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'limit' => ['nullable', 'integer', 'min:1', 'max:20'],
        ];
    }

    public function limit(): int
    {
        return (int) ($this->validated('limit') ?? self::DEFAULT_LIMIT);
    }

    public function queryParameters(): array
    {
        return [
            'limit' => [
                'description' => 'Quantidade de eventos (1 a 20). Assume '.self::DEFAULT_LIMIT.' quando ausente.',
                'example' => self::DEFAULT_LIMIT,
            ],
        ];
    }
}
