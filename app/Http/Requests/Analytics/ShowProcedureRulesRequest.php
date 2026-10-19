<?php

declare(strict_types=1);

namespace App\Http\Requests\Analytics;

use App\Http\Requests\Analytics\Concerns\InteractsWithAgeBand;
use App\Repositories\Contracts\ProcedureRepositoryInterface;
use App\Rules\BelongsToClinic;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Str;

class ShowProcedureRulesRequest extends FormRequest
{
    use InteractsWithAgeBand;

    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'procedure_id' => ['required', 'uuid', new BelongsToClinic(ProcedureRepositoryInterface::class)],
            ...$this->ageBandRules(),
        ];
    }

    public function messages(): array
    {
        return [
            'procedure_id.required' => 'O campo procedure_id é obrigatório.',
            'procedure_id.uuid' => 'O campo procedure_id não é um identificador válido.',
            ...$this->ageBandMessages(),
        ];
    }

    /**
     * Em minúsculas, a forma em que o identificador trafega na feature store e no serviço de ML.
     */
    public function procedureId(): string
    {
        return Str::lower((string) $this->validated('procedure_id'));
    }

    public function queryParameters(): array
    {
        return [
            'procedure_id' => [
                'description' => 'Procedimento da clínica de que partem as sequências.',
                'example' => '01900000-0000-7000-8000-000000000020',
            ],
            ...$this->ageBandQueryParameter(),
        ];
    }
}
