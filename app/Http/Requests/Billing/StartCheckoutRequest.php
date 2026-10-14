<?php

declare(strict_types=1);

namespace App\Http\Requests\Billing;

use App\Enums\BillingInterval;
use App\Enums\PlanCode;
use App\Rules\PlanOnSale;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StartCheckoutRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'plan' => ['required', 'string', Rule::enum(PlanCode::class), new PlanOnSale],
            'interval' => ['required', 'string', Rule::enum(BillingInterval::class)],
        ];
    }

    public function attributes(): array
    {
        return [
            'plan' => 'plano',
            'interval' => 'ciclo',
        ];
    }

    public function planCode(): PlanCode
    {
        return PlanCode::from($this->validated('plan'));
    }

    public function billingInterval(): BillingInterval
    {
        return BillingInterval::from($this->validated('interval'));
    }

    public function bodyParameters(): array
    {
        return [
            'plan' => [
                'description' => 'Plano a assinar: essencial ou profissional. O premium ainda não está à venda e responde 422.',
                'example' => 'profissional',
            ],
            'interval' => [
                'description' => 'Ciclo de cobrança: monthly ou annual.',
                'example' => 'monthly',
            ],
        ];
    }
}
