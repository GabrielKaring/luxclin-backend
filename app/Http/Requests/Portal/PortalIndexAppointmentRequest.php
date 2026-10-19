<?php

declare(strict_types=1);

namespace App\Http\Requests\Portal;

use App\Enums\AppointmentStatus;
use App\Enums\ClientAppointmentScope;
use App\Repositories\Contracts\ProcedureRepositoryInterface;
use App\Rules\BelongsToClinic;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class PortalIndexAppointmentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->hasRole('client') ?? false;
    }

    public function rules(): array
    {
        return [
            'scope' => ['nullable', Rule::enum(ClientAppointmentScope::class)],
            'status' => ['nullable', Rule::enum(AppointmentStatus::class)],
            'procedure_id' => ['nullable', 'uuid', new BelongsToClinic(ProcedureRepositoryInterface::class)],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:50'],
        ];
    }

    public function queryParameters(): array
    {
        return [
            'scope' => [
                'description' => 'Recorte temporal: `upcoming` (futuros, do próximo em diante) ou `past` (passados, do mais recente). Ausente devolve todos, do mais recente.',
                'example' => 'upcoming',
            ],
            'status' => [
                'description' => 'Filtra por situação do agendamento. Eixo independente do recorte temporal.',
                'example' => 'completed',
            ],
            'procedure_id' => [
                'description' => 'Restringe a um procedimento.',
                'example' => '01900000-0000-7000-8000-000000000003',
            ],
            'per_page' => [
                'description' => 'Itens por página (1 a 50).',
                'example' => 15,
            ],
        ];
    }
}
