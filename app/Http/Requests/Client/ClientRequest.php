<?php

declare(strict_types=1);

namespace App\Http\Requests\Client;

use App\Enums\Gender;
use App\Rules\ValidCpf;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

abstract class ClientRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'full_name' => ['required', 'string', 'max:255'],
            'cpf' => ['required', 'string', 'max:14', new ValidCpf],
            'birth_date' => ['required', 'date', 'before:today'],
            'phone' => ['required', 'string', 'max:20'],
            'email' => [
                'nullable',
                'email',
                'max:255',
                $this->emailUniqueRule(),
            ],
            'gender' => ['required', Rule::enum(Gender::class)],
            'notes' => ['nullable', 'string', 'max:1000'],
            'guardian_name' => ['nullable', 'string', 'max:255'],
            'guardian_cpf' => ['nullable', 'string', 'max:14', new ValidCpf],
            'is_vip' => ['sometimes', 'boolean'],
        ];
    }

    /**
     * Regra de unicidade do e-mail.
     *
     * Sem filtro de deleted_at: o índice users_email_unique conta registros
     * soft-deleted, então a validação também precisa contá-los para retornar
     * 422 em vez de deixar a escrita estourar um 500. Mesma semântica do CPF.
     */
    abstract protected function emailUniqueRule(): ValidationRule;

    public function bodyParameters(): array
    {
        return [
            'full_name' => ['description' => 'Nome completo do cliente/paciente.', 'example' => 'Maria Souza'],
            'cpf' => ['description' => 'CPF do cliente (único por clínica).', 'example' => '123.456.789-09'],
            'birth_date' => ['description' => 'Data de nascimento (YYYY-MM-DD).', 'example' => '1990-05-20'],
            'phone' => ['description' => 'Telefone/WhatsApp do cliente.', 'example' => '(48) 99999-9999'],
            'email' => ['description' => 'E-mail do cliente (opcional).', 'example' => 'maria.souza@email.com'],
            'gender' => ['description' => 'Gênero: male, female ou other.', 'example' => 'female'],
            'notes' => ['description' => 'Observações gerais (opcional).', 'example' => 'Alergia a dipirona.'],
            'guardian_name' => ['description' => 'Nome do responsável (obrigatório para menores de 18 anos).', 'example' => 'João Souza'],
            'guardian_cpf' => ['description' => 'CPF do responsável (obrigatório para menores de 18 anos).', 'example' => '987.654.321-00'],
            'is_vip' => ['description' => 'Marcação manual de paciente VIP. No cadastro, ausente vira false; na atualização, ausente mantém o valor atual.', 'example' => false],
        ];
    }
}
