<?php

declare(strict_types=1);

namespace App\Http\Requests\Client;

use App\Enums\Gender;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class PreviewClientImportRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'mapping' => ['nullable', 'array'],
            'default_gender' => ['nullable', Rule::enum(Gender::class)],
        ];
    }

    public function messages(): array
    {
        return [
            'mapping.array' => 'A associação de colunas precisa ser um objeto {campo: coluna}.',
            'default_gender.enum' => 'Gênero padrão inválido. Use male, female ou other.',
        ];
    }

    public function bodyParameters(): array
    {
        return [
            'mapping' => ['description' => 'Associação completa {campo: índice da coluna}, com o índice começando em 0, sobre o cabeçalho do arquivo já enviado. Campos: full_name, cpf, birth_date, phone, email, gender, guardian_name, guardian_cpf, notes. Sem ela, vale a associação automática pelo cabeçalho, e as linhas são recusadas por cada obrigatório que ficar sem coluna.', 'example' => ['full_name' => 0, 'cpf' => 1, 'birth_date' => 2, 'phone' => 3]],
            'default_gender' => ['description' => 'Gênero das linhas sem gênero: male, female ou other. Sem ele, essas linhas são recusadas.', 'example' => 'female'],
        ];
    }
}
