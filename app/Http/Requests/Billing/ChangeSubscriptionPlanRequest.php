<?php

declare(strict_types=1);

namespace App\Http\Requests\Billing;

class ChangeSubscriptionPlanRequest extends StartCheckoutRequest
{
    public function bodyParameters(): array
    {
        return [
            'plan' => [
                'description' => 'Plano desejado: essencial, profissional ou premium.',
                'example' => 'profissional',
            ],
            'interval' => [
                'description' => 'Ciclo desejado: monthly ou annual. Do anual para o mensal não há troca (422).',
                'example' => 'monthly',
            ],
        ];
    }
}
