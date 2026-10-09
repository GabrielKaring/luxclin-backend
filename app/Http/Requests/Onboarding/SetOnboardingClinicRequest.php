<?php

declare(strict_types=1);

namespace App\Http\Requests\Onboarding;

use App\Rules\UniqueClinicDocument;
use App\Rules\ValidCnpj;
use App\Rules\ValidUf;
use Illuminate\Foundation\Http\FormRequest;

class SetOnboardingClinicRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * O CNPJ é obrigatório também para a clínica provisionada, que já nasce com
     * ele e só pode reinformá-lo: a regra de unicidade desconsidera a própria
     * clínica, e quem recusa a troca é o serviço.
     *
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        return [
            'legal_name' => ['required', 'string', 'max:255'],
            'document' => ['bail', 'required', 'string', new ValidCnpj, new UniqueClinicDocument($this->user()?->clinic_id)],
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
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'document.'.ValidCnpj::class => 'Informe um CNPJ válido.',
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            'document' => 'CNPJ',
        ];
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public function bodyParameters(): array
    {
        return [
            'legal_name' => ['description' => 'Razão social da clínica.', 'example' => 'Luxclin Estética Ltda'],
            'document' => [
                'description' => 'CNPJ da clínica, numérico ou alfanumérico, com ou sem máscara. Não pode pertencer a outra clínica. A clínica que já tem CNPJ, a provisionada pela equipe Luxclin, envia o mesmo que consta em `clinic.document` do `GET /me`: ele não pode ser trocado neste passo.',
                'example' => '11.222.333/0001-81',
            ],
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
