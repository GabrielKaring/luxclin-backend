<?php

declare(strict_types=1);

namespace App\Http\Requests\Privacy;

use App\Enums\DataSubjectRequestChannel;
use App\Enums\DataSubjectRequestType;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreClinicDataSubjectRequestRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'type' => ['required', Rule::enum(DataSubjectRequestType::class)],
            'channel' => ['required', Rule::enum(DataSubjectRequestChannel::class)],
            'notes' => ['nullable', 'string', 'max:500'],
        ];
    }

    public function bodyParameters(): array
    {
        return [
            'type' => ['description' => 'Tipo de solicitação: export (portabilidade) ou deletion (exclusão).', 'example' => 'deletion'],
            'channel' => ['description' => 'Canal pelo qual o paciente fez o pedido: in_person, phone, email, whatsapp ou other.', 'example' => 'phone'],
            'notes' => ['description' => 'Observação sobre o atendimento do pedido, até 500 caracteres.', 'example' => 'Paciente ligou pedindo a exclusão dos dados.'],
        ];
    }
}
