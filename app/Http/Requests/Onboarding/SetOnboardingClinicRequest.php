<?php

declare(strict_types=1);

namespace App\Http\Requests\Onboarding;

use App\Rules\ValidUf;
use Illuminate\Foundation\Http\FormRequest;

class SetOnboardingClinicRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * O CNPJ não entra: ele foi validado no provisionamento e é exibido em
     * somente leitura. Reinformá-lo abriria caminho para trocar o documento da
     * clínica por dentro do cadastro.
     *
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        return [
            'legal_name' => ['required', 'string', 'max:255'],
            'phone' => ['required', 'string', 'max:20'],
            'zip_code' => ['required', 'string', 'regex:/^\d{5}-?\d{3}$/'],
            'street' => ['required', 'string', 'max:255'],
            'number' => ['required', 'string', 'max:20'],
            'complement' => ['nullable', 'string', 'max:255'],
            'district' => ['required', 'string', 'max:255'],
            'city' => ['required', 'string', 'max:255'],
            'state' => ['required', 'string', new ValidUf],
        ];
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public function bodyParameters(): array
    {
        return [
            'legal_name' => ['description' => 'Razão social da clínica.', 'example' => 'Luxclin Estética Ltda'],
            'phone' => ['description' => 'Telefone da clínica.', 'example' => '(11) 3333-4444'],
            'zip_code' => ['description' => 'CEP, com ou sem hífen.', 'example' => '01310-100'],
            'street' => ['description' => 'Logradouro.', 'example' => 'Avenida Paulista'],
            'number' => ['description' => 'Número.', 'example' => '1000'],
            'complement' => ['description' => 'Complemento. Opcional.', 'example' => 'Sala 42'],
            'district' => ['description' => 'Bairro.', 'example' => 'Bela Vista'],
            'city' => ['description' => 'Cidade.', 'example' => 'São Paulo'],
            'state' => ['description' => 'UF, com duas letras.', 'example' => 'SP'],
        ];
    }
}
