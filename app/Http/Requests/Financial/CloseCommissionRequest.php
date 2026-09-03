<?php

declare(strict_types=1);

namespace App\Http\Requests\Financial;

use App\Rules\ValidPeriod;
use Illuminate\Foundation\Http\FormRequest;

class CloseCommissionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'period' => ['required', new ValidPeriod],
        ];
    }

    public function bodyParameters(): array
    {
        return [
            'period' => [
                'description' => 'Período no formato YYYY-MM a ser fechado.',
                'example' => '2026-05',
            ],
        ];
    }
}
