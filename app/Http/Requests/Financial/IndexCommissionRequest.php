<?php

declare(strict_types=1);

namespace App\Http\Requests\Financial;

use App\Rules\ValidPeriod;
use Illuminate\Foundation\Http\FormRequest;

class IndexCommissionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * O `professional_id` é validado só quanto ao formato. Quem pode filtrar
     * por quem é regra de negócio e vive no CommissionService: para o papel
     * professional o parâmetro é ignorado, não recusado, e um profissional de
     * outra clínica devolve lista vazia pelo HasTenantScope — não 422.
     */
    public function rules(): array
    {
        return [
            'period' => ['nullable', new ValidPeriod],
            'professional_id' => ['nullable', 'uuid'],
        ];
    }

    public function queryParameters(): array
    {
        return [
            'period' => [
                'description' => 'Filtra as comissões pelo período de competência (YYYY-MM).',
                'example' => '2026-05',
            ],
            'professional_id' => [
                'description' => 'Filtra por profissional. Ignorado para o papel professional, que recebe sempre apenas as próprias comissões.',
                'example' => '01900000-0000-7000-8000-000000000002',
            ],
        ];
    }
}
