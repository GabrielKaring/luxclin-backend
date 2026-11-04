<?php

declare(strict_types=1);

namespace App\Http\Requests\Ml;

use App\Rules\OutcomeWindowClosed;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Http\FormRequest;

class ShowEvaluationUnitsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $this->merge([
            'tenant_id' => $this->header('X-Tenant-Id'),
        ]);
    }

    public function rules(): array
    {
        return [
            'tenant_id' => ['required', 'uuid'],
            'feature_date' => ['bail', 'required', 'date_format:Y-m-d', new OutcomeWindowClosed],
        ];
    }

    public function messages(): array
    {
        return [
            'tenant_id.required' => 'O header X-Tenant-Id é obrigatório.',
            'tenant_id.uuid' => 'O header X-Tenant-Id não é um identificador válido.',
            'feature_date.required' => 'O campo feature_date é obrigatório.',
            'feature_date.date_format' => 'O campo feature_date deve estar no formato YYYY-MM-DD.',
        ];
    }

    public function tenantId(): string
    {
        return (string) $this->validated('tenant_id');
    }

    public function featureDate(): CarbonImmutable
    {
        return CarbonImmutable::createFromFormat('Y-m-d', (string) $this->validated('feature_date'))->startOfDay();
    }
}
