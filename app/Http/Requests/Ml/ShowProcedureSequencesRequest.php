<?php

declare(strict_types=1);

namespace App\Http\Requests\Ml;

use App\Enums\AgeBand;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ShowProcedureSequencesRequest extends FormRequest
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
            'procedure_id' => ['required', 'uuid'],
            'age_band' => ['nullable', 'string', Rule::in(AgeBand::labels())],
            'feature_date' => ['nullable', 'date_format:Y-m-d', 'before_or_equal:today'],
        ];
    }

    public function messages(): array
    {
        return [
            'tenant_id.required' => 'O header X-Tenant-Id é obrigatório.',
            'tenant_id.uuid' => 'O header X-Tenant-Id não é um identificador válido.',
            'procedure_id.required' => 'O campo procedure_id é obrigatório.',
            'procedure_id.uuid' => 'O campo procedure_id não é um identificador válido.',
            'age_band.in' => 'A faixa etária informada não existe nesta fonte.',
            'feature_date.date_format' => 'O campo feature_date deve estar no formato YYYY-MM-DD.',
            'feature_date.before_or_equal' => 'O campo feature_date não pode ser uma data futura.',
        ];
    }

    public function tenantId(): string
    {
        return (string) $this->validated('tenant_id');
    }

    public function procedureId(): string
    {
        return (string) $this->validated('procedure_id');
    }

    public function ageBand(): ?AgeBand
    {
        $label = $this->validated('age_band');

        return is_string($label) ? AgeBand::fromLabel($label) : null;
    }

    public function featureDate(): ?CarbonImmutable
    {
        $date = $this->validated('feature_date');

        return is_string($date) ? CarbonImmutable::createFromFormat('Y-m-d', $date)->startOfDay() : null;
    }
}
