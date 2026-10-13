<?php

declare(strict_types=1);

namespace App\Http\Requests\Billing;

use App\Enums\CancellationReason;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class CancelSubscriptionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'reason' => ['required', 'string', Rule::enum(CancellationReason::class)],
            'comment' => ['nullable', 'string', 'max:1000'],
        ];
    }

    public function attributes(): array
    {
        return [
            'reason' => 'motivo',
            'comment' => 'comentário',
        ];
    }

    public function cancellationReason(): CancellationReason
    {
        return CancellationReason::from($this->validated('reason'));
    }

    public function comment(): ?string
    {
        return $this->validated('comment');
    }

    public function bodyParameters(): array
    {
        return [
            'reason' => [
                'description' => 'Motivo do cancelamento: too_expensive, missing_features, not_using, switching_provider, closing_business ou other.',
                'example' => 'too_expensive',
            ],
            'comment' => [
                'description' => 'Comentário livre do owner, até 1000 caracteres. Opcional: ausente, null ou vazio fica sem comentário.',
                'example' => 'Vamos voltar depois da reforma da clínica.',
            ],
        ];
    }
}
